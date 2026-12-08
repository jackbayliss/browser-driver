// Injected into every page. Waits and checks run here, next to the DOM, so the driver
// never polls over the wire: one round trip resolves the moment a condition holds.
(() => {
    if (globalThis.__driver) {
        return;
    }

    const FALLBACK_TICK_MS = 16;
    const ANIMATION_EVENTS = ['transitionend', 'transitioncancel', 'animationend', 'animationcancel'];

    const SCOPE = ' >>> ';

    // Elements handed out to clients by number, for WebDriver-style element references. A handle
    // goes stale when its element leaves the document, and every handle goes with a navigation.
    const handles = new Map();
    const handleIds = new WeakMap();
    let nextHandle = 1;

    const remember = (el) => {
        if (!handleIds.has(el)) {
            handleIds.set(el, nextHandle);
            handles.set(nextHandle++, el);
        }

        return handleIds.get(el);
    };

    const element = (id) => {
        const el = handles.get(Number(id));

        if (!el || !el.isConnected) {
            throw new Error(`stale element reference: element ${id} is no longer in the document`);
        }

        return el;
    };

    const tryQuery = (root, selector) => {
        try {
            return root.querySelector(selector);
        } catch {
            return null;
        }
    };

    // Dusk-style lookups, by prefix: "button=Save" (selector, name, value or text, in that order),
    // "link=Docs" (link text) and "field=email" (id, then input, textarea or select name).
    const findButton = (root, text) => {
        const candidates = [...root.querySelectorAll('button, input[type=submit], input[type=button], input[type=reset]')];

        return tryQuery(root, text)
            ?? candidates.find((el) => el.name === text)
            ?? candidates.find((el) => el.tagName === 'INPUT' && el.value === text)
            ?? candidates.find((el) => textOf(el).includes(text));
    };

    // The first displayed link with the text, as Dusk's :visible lookup finds it, else any link.
    const findLink = (root, text) => {
        const links = [...root.querySelectorAll('a')].filter((el) => textOf(el).includes(text));

        return links.find((el) => isDisplayed(el)) ?? links[0];
    };

    const findField = (root, name) => {
        const escaped = CSS.escape(name);

        return tryQuery(root, `#${escaped}`)
            ?? tryQuery(root, `input[name="${escaped}"]`)
            ?? tryQuery(root, `textarea[name="${escaped}"]`)
            ?? tryQuery(root, `select[name="${escaped}"]`)
            ?? tryQuery(root, name);
    };

    const find = (root, selector) => {
        if (selector.startsWith('handle=')) return handles.get(Number(selector.slice(7)))?.isConnected ? handles.get(Number(selector.slice(7))) : null;
        if (selector.startsWith('button=')) return findButton(root, selector.slice(7));
        if (selector.startsWith('link=')) return findLink(root, selector.slice(5));
        if (selector.startsWith('field=')) return findField(root, selector.slice(6));

        return root.querySelector(selector);
    };

    // "form >>> button=Save" looks for the button inside the first form: how Dusk's with() scopes.
    const scopeOf = (selector) => {
        const parts = selector.split(SCOPE);
        const target = parts.pop();
        let root = document;

        for (const part of parts) {
            root = find(root, part);

            // A scope that lands on a same-origin frame carries on inside its document.
            if (root instanceof HTMLIFrameElement || root instanceof HTMLFrameElement) {
                root = root.contentDocument;
            }

            if (!root) {
                return { root: null, target };
            }
        }

        return { root, target };
    };

    const $ = (selector) => {
        const { root, target } = scopeOf(selector);

        return root && (target === '' ? root : find(root, target));
    };

    const $$ = (selector) => {
        const { root, target } = scopeOf(selector);

        return root ? [...root.querySelectorAll(target)] : [];
    };

    // Resolve with check()'s first truthy value. Re-checks on every DOM mutation and animation end,
    // with a one-frame fallback tick for changes neither reports (layout, scroll). A timeout of
    // zero checks once and fails straight away.
    const until = (check, timeout, describe) => new Promise((resolve, reject) => {
        try {
            const value = check();

            if (value) {
                return resolve(value);
            }
        } catch (error) {
            return reject(error);
        }

        if (timeout <= 0) {
            return reject(new Error(describe()));
        }

        let settled = false;

        const finish = (callback, value) => {
            if (settled) {
                return;
            }

            settled = true;
            observer.disconnect();
            clearInterval(tick);
            clearTimeout(timer);
            ANIMATION_EVENTS.forEach((name) => document.removeEventListener(name, recheck, true));
            callback(value);
        };

        const recheck = () => {
            try {
                const value = check();

                if (value) {
                    finish(resolve, value);
                }
            } catch (error) {
                finish(reject, error);
            }
        };

        const observer = new MutationObserver(recheck);
        const tick = setInterval(recheck, FALLBACK_TICK_MS);
        const timer = setTimeout(() => finish(reject, new Error(`Timed out after ${timeout}ms: ${describe()}`)), timeout);

        observer.observe(document, { subtree: true, childList: true, attributes: true, characterData: true });
        ANIMATION_EVENTS.forEach((name) => document.addEventListener(name, recheck, true));
    });

    // Rendered text, as a user (and WebDriver) sees it: hidden elements and script contents left out.
    // Line breaks are kept and spaces within a line collapsed, as WebDriver's getText() reads it.
    const textOf = (el) => (el.innerText ?? el.textContent ?? '')
        .replace(/[^\S\n]+/g, ' ')
        .replace(/ ?\n ?/g, '\n')
        .trim();

    const contains = (text, part, ignoreCase) => ignoreCase ? text.toLowerCase().includes(part.toLowerCase()) : text.includes(part);

    const found = (selector, timeout) => until(() => $(selector), timeout, () => `${selector} was not found`);

    const isVisible = (el) => {
        if (!el || !el.isConnected) {
            return false;
        }

        const rect = el.getBoundingClientRect();

        return rect.width > 0 && rect.height > 0 && getComputedStyle(el).visibility !== 'hidden';
    };

    // Displayed as WebDriver means it: visible, and not faded out to opacity 0 by itself or an
    // ancestor. waitFor and waitUntilMissing, assertVisible and assertMissing all use this.
    const isDisplayed = (el) => {
        if (!isVisible(el)) {
            return false;
        }

        for (let node = el; node instanceof Element; node = node.parentElement) {
            if (getComputedStyle(node).opacity === '0') {
                return false;
            }
        }

        return true;
    };

    const isAnimating = (el) => document.getAnimations().some((animation) => {
        const target = animation.effect?.target;

        return animation.playState === 'running' && target && (target === el || target.contains(el));
    });

    // The point to click, once the element is visible, enabled, still, and not covered by anything else.
    const clickablePoint = (el) => {
        if (!isVisible(el) || el.disabled || getComputedStyle(el).pointerEvents === 'none' || isAnimating(el)) {
            return null;
        }

        const view = el.ownerDocument.defaultView;
        let rect = el.getBoundingClientRect();

        if (rect.top < 0 || rect.left < 0 || rect.bottom > view.innerHeight || rect.right > view.innerWidth) {
            el.scrollIntoView({ block: 'center', inline: 'center', behavior: 'instant' });
            rect = el.getBoundingClientRect();
        }

        const x = rect.left + rect.width / 2;
        const y = rect.top + rect.height / 2;
        const hit = el.ownerDocument.elementFromPoint(x, y);

        if (!hit || (hit !== el && !el.contains(hit))) {
            return null;
        }

        // Inside frames, the point moves by each frame's content box to reach the top viewport.
        let [left, top] = [x, y];

        for (let frame = view.frameElement; frame; frame = frame.ownerDocument.defaultView.frameElement) {
            const box = frame.getBoundingClientRect();
            left += box.left + frame.clientLeft;
            top += box.top + frame.clientTop;
        }

        return { el, x: left, y: top };
    };

    const editable = (selector) => {
        const el = $(selector);

        return isVisible(el) && !el.disabled && !el.readOnly ? el : null;
    };

    const focusAndSelect = (el) => {
        el.focus();

        if (typeof el.select === 'function') {
            el.select();
        } else {
            const range = document.createRange();
            range.selectNodeContents(el);
            getSelection().removeAllRanges();
            getSelection().addRange(range);
        }
    };

    // Batches can't send trusted input, so they dispatch the same sequence a real click produces.
    const syntheticClick = ({ el, x, y }) => {
        const init = { bubbles: true, cancelable: true, composed: true, clientX: x, clientY: y, button: 0, view: window };

        el.dispatchEvent(new PointerEvent('pointerdown', init));
        el.dispatchEvent(new MouseEvent('mousedown', init));
        el.focus?.();
        el.dispatchEvent(new PointerEvent('pointerup', init));
        el.dispatchEvent(new MouseEvent('mouseup', init));
        el.dispatchEvent(new MouseEvent('click', init));
    };

    // Uses the prototype's setter so frameworks that track input values (React, Vue) see the change.
    const syntheticFill = (el, text) => {
        if (el.isContentEditable) {
            el.textContent = text;
        } else {
            const prototype = el instanceof HTMLTextAreaElement ? HTMLTextAreaElement.prototype : HTMLInputElement.prototype;
            Object.getOwnPropertyDescriptor(prototype, 'value').set.call(el, text);
        }

        el.dispatchEvent(new InputEvent('input', { bubbles: true, inputType: 'insertText', data: text }));
        el.dispatchEvent(new Event('change', { bubbles: true }));
    };

    const api = {
        async point(selector, timeout) {
            const { x, y } = await until(() => clickablePoint($(selector)), timeout, () => `${selector} is not clickable`);

            return { x, y };
        },

        // Finds elements the way WebDriver's locator strategies do, optionally inside another
        // handed-out element, and returns their handles.
        locate(using, value, parent) {
            const root = parent ? element(parent) : document;
            const links = () => [...root.querySelectorAll('a')];
            let found;

            switch (using) {
                case 'xpath': {
                    const result = document.evaluate(value, root, null, XPathResult.ORDERED_NODE_SNAPSHOT_TYPE, null);
                    found = Array.from({ length: result.snapshotLength }, (_, i) => result.snapshotItem(i));
                    break;
                }
                case 'id': found = [...root.querySelectorAll(`#${CSS.escape(value)}`)]; break;
                case 'name': found = [...root.querySelectorAll(`[name="${CSS.escape(value)}"]`)]; break;
                case 'class name': found = [...root.querySelectorAll(`.${CSS.escape(value)}`)]; break;
                case 'link text': found = links().filter((a) => textOf(a) === value); break;
                case 'partial link text': found = links().filter((a) => textOf(a).includes(value)); break;
                default: found = value.includes(SCOPE) ? $$(value) : [...root.querySelectorAll(value)];
            }

            return found.filter((node) => node instanceof Element).map(remember);
        },

        handleOf(selector) {
            const el = selector === null ? document.activeElement : $(selector);

            return el ? remember(el) : null;
        },

        el: element,

        async focus(selector, timeout) {
            focusAndSelect(await until(() => editable(selector), timeout, () => `${selector} is not editable`));

            return true;
        },

        // Focuses the element for keys() as WebDriver does: an element that isn't focused yet gets
        // focus with the caret after its text; one that is keeps its caret where it is.
        async focusEnd(selector, timeout) {
            const el = await found(selector, timeout);

            if (document.activeElement !== el) {
                el.focus();

                if (typeof el.value === 'string' && typeof el.setSelectionRange === 'function') {
                    try {
                        el.setSelectionRange(el.value.length, el.value.length);
                    } catch {
                        // Inputs like type=email don't support selection ranges.
                    }
                }
            }

            return true;
        },

        async text(selector, expected, partial, timeout) {
            await until(() => {
                const el = $(selector);

                return el && (partial ? textOf(el).includes(expected) : textOf(el) === expected);
            }, timeout, () => {
                const el = $(selector);

                return el ? `${selector} has text "${textOf(el)}", expected "${expected}"` : `${selector} was not found`;
            });

            return true;
        },

        async count(selector, expected, timeout) {
            await until(
                () => $$(selector).length === expected,
                timeout,
                () => `${selector} matched ${$$(selector).length} elements, expected ${expected}`,
            );

            return true;
        },

        // Any one of the expected texts will do, as Str::contains() takes them.
        async sees(selector, expected, ignoreCase, timeout) {
            const has = (el) => [].concat(expected).some((text) => contains(textOf(el), String(text), ignoreCase));

            await until(() => {
                const el = $(selector);

                return el && has(el);
            }, timeout, () => {
                const el = $(selector);

                return el ? `${selector} has text "${textOf(el)}", expected "${expected}"` : `${selector} was not found`;
            });

            return true;
        },

        async noText(selector, unexpected, ignoreCase, timeout) {
            await until(() => {
                const el = $(selector);

                return el && !contains(textOf(el), unexpected, ignoreCase);
            }, timeout, () => $(selector) ? `${selector} still contains "${unexpected}"` : `${selector} was not found`);

            return true;
        },

        async read(selector, timeout) {
            return textOf(await found(selector, timeout));
        },

        async value(selector, timeout) {
            return (await found(selector, timeout)).value ?? null;
        },

        async attribute(selector, name, timeout) {
            return (await found(selector, timeout)).getAttribute(name);
        },

        async setValue(selector, value, timeout) {
            syntheticFill(await found(selector, timeout), value);

            return true;
        },

        async inputValue(selector, expected, timeout) {
            await until(() => $(selector)?.value === expected, timeout, () => {
                const el = $(selector);

                return el ? `${selector} has value "${el.value}", expected "${expected}"` : `${selector} was not found`;
            });

            return true;
        },

        async checked(selector, timeout) {
            return Boolean((await found(selector, timeout)).checked);
        },

        async isChecked(selector, expected, timeout) {
            await until(() => {
                const el = $(selector);

                return el && Boolean(el.checked) === expected;
            }, timeout, () => `${selector} is ${expected ? 'not checked' : 'checked'}`);

            return true;
        },

        async select(selector, value, timeout) {
            const el = await until(() => {
                const el = $(selector);

                return el && !el.disabled ? el : null;
            }, timeout, () => `${selector} is not selectable`);

            const options = [...el.options];
            const option = options.find((o) => o.value === String(value)) ?? options.find((o) => textOf(o) === String(value));

            if (!option) {
                throw new Error(`${selector} has no option "${value}"`);
            }

            el.value = option.value;
            el.dispatchEvent(new Event('input', { bubbles: true }));
            el.dispatchEvent(new Event('change', { bubbles: true }));

            return true;
        },

        // Dusk-style path match: "*" is a wildcard.
        async pathIs(expected, timeout) {
            const pattern = new RegExp(`^${expected.split('*').map((part) => part.replace(/[.+?^${}()|[\]\\]/g, '\\$&')).join('.*')}$`);

            await until(() => pattern.test(location.pathname), timeout, () => `the path is "${location.pathname}", expected "${expected}"`);

            return true;
        },

        // Waits for a script, written as a function body or a bare expression, to return something truthy.
        async waitScript(source, timeout) {
            const body = source.trimStart().startsWith('return') ? source : `return ${source}`;
            const check = new Function(body);

            await until(() => check(), timeout, () => `"${source}" never returned true`);

            return true;
        },

        async present(selector, timeout) {
            await found(selector, timeout);

            return true;
        },

        async visible(selector, timeout) {
            await until(() => isDisplayed($(selector)), timeout, () => `${selector} is not visible`);

            return true;
        },

        async gone(selector, timeout) {
            await until(() => !isDisplayed($(selector)), timeout, () => `${selector} is still visible`);

            return true;
        },

        async batch(steps, timeout) {
            for (const [index, step] of steps.entries()) {
                try {
                    await perform(step, timeout);
                } catch (error) {
                    throw new Error(`Step ${index + 1} (${step.op} ${step.selector}): ${error.message}`);
                }
            }

            return true;
        },
    };

    const perform = async (step, timeout) => {
        switch (step.op) {
            case 'click':
                return syntheticClick(await until(() => clickablePoint($(step.selector)), timeout, () => `${step.selector} is not clickable`));
            case 'fill': {
                const el = await until(() => editable(step.selector), timeout, () => `${step.selector} is not editable`);
                el.focus();
                return syntheticFill(el, step.text);
            }
            case 'expect_text':
                return api.text(step.selector, step.text, false, timeout);
            case 'expect_contains':
                return api.text(step.selector, step.text, true, timeout);
            case 'expect_count':
                return api.count(step.selector, step.count, timeout);
            case 'expect_visible':
                return api.visible(step.selector, timeout);
            case 'expect_gone':
                return api.gone(step.selector, timeout);
            default:
                throw new Error(`Unknown step "${step.op}"`);
        }
    };

    Object.defineProperty(globalThis, '__driver', { value: Object.freeze(api), enumerable: false });
})();

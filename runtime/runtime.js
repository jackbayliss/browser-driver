// Injected into every page. Waits and checks run here, next to the DOM, so the driver
// never polls over the wire: one round trip resolves the moment a condition holds.
(() => {
    if (globalThis.__driver) {
        return;
    }

    const FALLBACK_TICK_MS = 16;
    const ANIMATION_EVENTS = ['transitionend', 'transitioncancel', 'animationend', 'animationcancel'];

    const SCOPE = ' >>> ';

    // How long navigating away waits for the page's own requests, such as a fire-and-forget save.
    const SETTLE_MS = 2000;

    let pendingRequests = 0;
    const requestDone = () => pendingRequests--;

    const nativeFetch = globalThis.fetch;

    if (nativeFetch) {
        globalThis.fetch = function (...args) {
            pendingRequests++;

            return nativeFetch.apply(this, args).finally(requestDone);
        };
    }

    const nativeSend = XMLHttpRequest.prototype.send;

    XMLHttpRequest.prototype.send = function (...args) {
        pendingRequests++;
        this.addEventListener('loadend', requestDone, { once: true });

        return nativeSend.apply(this, args);
    };

    // The last dragstart, caught before the page's own listeners, so the driver can tell when its
    // mouse input began a native drag the page didn't cancel, and carry it on with drag events.
    let dragStart = null;

    addEventListener('dragstart', (event) => dragStart = event, true);

    // Timers a page sets to finish a change it's making, like Bootstrap's fallback for a transition
    // of 0s. Checks let them run first, so they never act on a change that's only half done.
    const SHORT_TIMER_MS = 20;
    const TIMERS_RUN_MS = 50;
    const AUTOFOCUS_MS = 1000;

    const nativeSetTimeout = globalThis.setTimeout;
    const nativeClearTimeout = globalThis.clearTimeout;
    const nativeRequestAnimationFrame = globalThis.requestAnimationFrame;
    const shortTimers = new Set();

    globalThis.setTimeout = function (callback, delay, ...args) {
        if (typeof callback !== 'function' || (Number(delay) || 0) > SHORT_TIMER_MS) {
            return nativeSetTimeout.call(this, callback, delay, ...args);
        }

        const id = nativeSetTimeout.call(this, (...callbackArgs) => {
            shortTimers.delete(id);
            callback(...callbackArgs);
        }, delay, ...args);

        shortTimers.add(id);

        return id;
    };

    globalThis.clearTimeout = function (id) {
        shortTimers.delete(id);

        return nativeClearTimeout.call(this, id);
    };

    // Resolves once the short timers pending now, and any they set, have run, or after a while
    // for a page that keeps setting them.
    const timersRun = () => new Promise((resolve) => {
        const giveUpAt = performance.now() + TIMERS_RUN_MS;
        const poll = () => shortTimers.size === 0 || performance.now() >= giveUpAt ? resolve() : nativeSetTimeout(poll, 1);

        poll();
    });

    // Chrome focuses an autofocus element as it draws the next frame, which can be after the page has
    // loaded. It does so once per document, so only the first check of one waits for that frame.
    let autofocused = false;

    // A busy machine can be slow to draw, so this waits far longer than it takes, and for a second
    // frame. The limit is only reached where no frames are drawn at all, as in a hidden page.
    const autofocusRun = () => new Promise((resolve) => {
        autofocused = document.readyState === 'complete';
        nativeRequestAnimationFrame(() => nativeRequestAnimationFrame(() => resolve()));
        nativeSetTimeout(resolve, AUTOFOCUS_MS);
    });

    // For checks that answer at once: lets what the page is in the middle of doing finish first.
    const changesRun = async () => {
        if (!autofocused && document.querySelector('[autofocus]')) {
            await autofocusRun();
        }

        if (shortTimers.size > 0) {
            await timersRun();
        }
    };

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

    /* @playwright */

    const $ = (selector) => {
        if (isPlaywright(selector)) {
            return playwright$(selector);
        }

        const { root, target } = scopeOf(selector);

        return root && (target === '' ? root : find(root, target));
    };

    const $$ = (selector) => {
        if (isPlaywright(selector)) {
            return playwrightAll(selector.replace(/^pw!?=/, ''));
        }

        const { root, target } = scopeOf(selector);

        return root ? [...root.querySelectorAll(target)] : [];
    };

    // Resolve with check()'s first truthy value. Re-checks on every DOM mutation and animation end,
    // with a one-frame fallback tick for changes neither reports (layout, scroll). A timeout of
    // zero checks once and fails straight away.
    const until = (check, timeout, describe) => shortTimers.size > 0
        ? timersRun().then(() => untilNow(check, timeout, describe))
        : untilNow(check, timeout, describe);

    const untilNow = (check, timeout, describe) => new Promise((resolve, reject) => {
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
            nativeClearTimeout(timer);
            ANIMATION_EVENTS.forEach((name) => document.removeEventListener(name, recheck, true));
            callback(value);
        };

        let confirming = false;

        // A change that made the condition true may not be finished yet, so resolve only if it
        // still holds once the short timers the change set off have run.
        const recheck = () => {
            if (confirming) {
                return;
            }

            try {
                if (!check()) {
                    return;
                }

                confirming = true;

                timersRun().then(() => {
                    confirming = false;

                    const value = check();

                    if (value) {
                        finish(resolve, value);
                    }
                }).catch((error) => finish(reject, error));
            } catch (error) {
                finish(reject, error);
            }
        };

        const observer = new MutationObserver(recheck);
        const tick = setInterval(recheck, FALLBACK_TICK_MS);
        const timer = nativeSetTimeout(() => finish(reject, new Error(`Timed out after ${timeout}ms: ${describe()}`)), timeout);

        observer.observe(document, { subtree: true, childList: true, attributes: true, characterData: true });
        ANIMATION_EVENTS.forEach((name) => document.addEventListener(name, recheck, true));
    });

    // Rendered text, as a user (and WebDriver) sees it: hidden elements and script contents left out.
    // Line breaks are kept and spaces within a line collapsed, as WebDriver's getText() reads it.
    // innerText already collapses spaces as CSS lays them out, so preformatted text keeps its own.
    const textOf = (el) => el.innerText !== undefined
        ? el.innerText.replace(/\u00a0/g, ' ').replace(/ +\n/g, '\n').trim()
        : (el.textContent ?? '').replace(/[^\S\n]+/g, ' ').replace(/ ?\n ?/g, '\n').trim();

    const contains = (text, part, ignoreCase) => ignoreCase ? text.toLowerCase().includes(part.toLowerCase()) : text.includes(part);

    const found = (selector, timeout) => until(() => $(selector), timeout, () => `${selector} was not found`);

    // An option in a closed select has no box of its own, so WebDriver judges it by its select.
    const boxed = (el) => el instanceof HTMLOptionElement || el instanceof HTMLOptGroupElement ? el.closest('select') : el;

    const isVisible = (el) => {
        el = boxed(el);

        if (!el || !el.isConnected) {
            return false;
        }

        const rect = el.getBoundingClientRect();

        return rect.width > 0 && rect.height > 0 && getComputedStyle(el).visibility !== 'hidden';
    };

    // Displayed as WebDriver means it: visible, and not faded out to opacity 0 by itself or an
    // ancestor. waitFor and waitUntilMissing, assertVisible and assertMissing all use this.
    const isDisplayed = (el) => {
        el = boxed(el);

        if (!isVisible(el)) {
            return false;
        }

        const rect = el.getBoundingClientRect();

        for (let node = el; node instanceof Element; node = node.parentElement) {
            const style = getComputedStyle(node);

            if (style.opacity === '0') {
                return false;
            }

            // Clipped wholly out of an ancestor that hides its overflow, as a collapsed panel does.
            if (node !== el && ['hidden', 'clip'].some((value) => style.overflowX === value || style.overflowY === value)) {
                const box = node.getBoundingClientRect();

                if (rect.right <= box.left || rect.left >= box.right || rect.bottom <= box.top || rect.top >= box.bottom) {
                    return false;
                }
            }
        }

        return true;
    };

    const isAnimating = (el) => document.getAnimations().some((animation) => {
        const target = animation.effect?.target;

        return animation.playState === 'running' && target && (target === el || target.contains(el));
    });

    // A CSS transition running anywhere on the page. Widgets like Bootstrap's collapse ignore input
    // until their transition ends, even when the element clicked isn't the one moving.
    const isTransitioning = () => document.getAnimations().some((animation) => animation instanceof CSSTransition && animation.playState === 'running');

    // Whether the point is scrolled out of a container's view, though it may still be inside the window.
    const isScrolledAway = (el, x, y) => {
        for (let node = el.parentElement; node && node !== el.ownerDocument.body; node = node.parentElement) {
            const { overflowX, overflowY } = getComputedStyle(node);

            if (overflowX !== 'visible' || overflowY !== 'visible') {
                const box = node.getBoundingClientRect();

                if (x < box.left || x > box.right || y < box.top || y > box.bottom) {
                    return true;
                }
            }
        }

        return false;
    };

    // The point to click, once the element is visible, enabled, still, and not covered by anything
    // else, and the page has no transition in progress.
    const clickablePoint = (el, local = false) => {
        if (!isVisible(el) || el.disabled || getComputedStyle(el).pointerEvents === 'none' || isAnimating(el) || isTransitioning()) {
            return null;
        }

        const view = el.ownerDocument.defaultView;
        const rect = el.getBoundingClientRect();
        let x, y;

        const isHit = () => {
            const { left, top, width, height } = el.getBoundingClientRect();
            [x, y] = [left + width / 2, top + height / 2];

            const hit = el.ownerDocument.elementFromPoint(x, y);

            return hit !== null && (hit === el || el.contains(hit));
        };

        const scroll = () => el.scrollIntoView({ block: 'center', inline: 'center', behavior: 'instant' });

        if (rect.top < 0 || rect.left < 0 || rect.bottom > view.innerHeight || rect.right > view.innerWidth) {
            scroll();
        }

        if (!isHit()) {
            if (!isScrolledAway(el, x, y)) {
                return null;
            }

            scroll();

            if (!isHit()) {
                return null;
            }
        }

        // Inside frames, the point moves by each frame's content box to reach the top viewport,
        // unless the driver is running in the frame itself, and places it there.
        let [left, top] = [x, y];

        for (let frame = local ? null : view.frameElement; frame; frame = frame.ownerDocument.defaultView.frameElement) {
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
        async point(selector, timeout, local = false) {
            // An option is chosen, not clicked: its box is empty while the list is closed, so
            // ChromeDriver selects it and fires the select's events, and so does this.
            const option = $(selector);

            if (option instanceof HTMLOptionElement) {
                const select = await until(() => {
                    const select = option.closest('select');

                    return isVisible(select) && !select.disabled && !option.disabled ? select : null;
                }, timeout, () => `${selector} is not selectable`);

                option.selected = select.multiple ? !option.selected : true;
                select.dispatchEvent(new Event('input', { bubbles: true }));
                select.dispatchEvent(new Event('change', { bubbles: true }));

                return { chosen: true };
            }

            const { x, y } = await until(() => clickablePoint($(selector), local), timeout, () => `${selector} is not clickable`);

            return { x, y };
        },

        // Whether a press on the element could begin a native drag: what's under its middle, or an
        // ancestor, is draggable, as images, links and draggable="true" elements are.
        draggable(selector) {
            const el = $(selector);

            if (!el) {
                return false;
            }

            const rect = el.getBoundingClientRect();
            const hit = el.ownerDocument.elementFromPoint(rect.left + rect.width / 2, rect.top + rect.height / 2) ?? el;

            for (let node = hit; node instanceof Element; node = node.parentElement) {
                if (node.draggable) {
                    return true;
                }
            }

            return false;
        },

        // Whether a native drag began since the last time this was asked: a dragstart the page
        // didn't cancel. A drag that's still in the pointer's hands checks after each move.
        dragStarted() {
            const started = dragStart !== null && !dragStart.defaultPrevented;
            dragStart = null;

            return started;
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

        // The element itself, for the driver to hand to CDP commands that act on DOM nodes.
        pick: (selector) => $(selector),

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

        // Lets the page's requests finish before navigating away, giving up quietly after a while.
        async settled(timeout) {
            try {
                await until(() => pendingRequests <= 0, Math.min(timeout, SETTLE_MS), () => 'requests are still in flight');
            } catch {
                // Navigate anyway: a long poll never settles.
            }

            return true;
        },

        ...playwrightApi,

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

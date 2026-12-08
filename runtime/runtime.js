// Injected into every page. Waits and checks run here, next to the DOM, so the driver
// never polls over the wire: one round trip resolves the moment a condition holds.
(() => {
    if (globalThis.__driver) {
        return;
    }

    const FALLBACK_TICK_MS = 16;
    const ANIMATION_EVENTS = ['transitionend', 'transitioncancel', 'animationend', 'animationcancel'];

    const $ = (selector) => document.querySelector(selector);

    // Resolve with check()'s first truthy value. Re-checks on every DOM mutation and animation end,
    // with a one-frame fallback tick for changes neither reports (layout, scroll).
    const until = (check, timeout, describe) => new Promise((resolve, reject) => {
        try {
            const value = check();

            if (value) {
                return resolve(value);
            }
        } catch (error) {
            return reject(error);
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

    const textOf = (el) => (el.textContent ?? '').replace(/\s+/g, ' ').trim();

    const isVisible = (el) => {
        if (!el || !el.isConnected) {
            return false;
        }

        const rect = el.getBoundingClientRect();

        return rect.width > 0 && rect.height > 0 && getComputedStyle(el).visibility !== 'hidden';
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

        let rect = el.getBoundingClientRect();

        if (rect.top < 0 || rect.left < 0 || rect.bottom > innerHeight || rect.right > innerWidth) {
            el.scrollIntoView({ block: 'center', inline: 'center', behavior: 'instant' });
            rect = el.getBoundingClientRect();
        }

        const x = rect.left + rect.width / 2;
        const y = rect.top + rect.height / 2;
        const hit = document.elementFromPoint(x, y);

        return hit && (hit === el || el.contains(hit)) ? { el, x, y } : null;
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

        async focus(selector, timeout) {
            focusAndSelect(await until(() => editable(selector), timeout, () => `${selector} is not editable`));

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
                () => document.querySelectorAll(selector).length === expected,
                timeout,
                () => `${selector} matched ${document.querySelectorAll(selector).length} elements, expected ${expected}`,
            );

            return true;
        },

        async visible(selector, timeout) {
            await until(() => isVisible($(selector)), timeout, () => `${selector} is not visible`);

            return true;
        },

        async gone(selector, timeout) {
            await until(() => !$(selector), timeout, () => `${selector} is still present`);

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

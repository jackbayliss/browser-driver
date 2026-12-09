// The Playwright half of the in-page runtime, for the Pest adapter (clients/php/src/Pest).
// Pest's browser API speaks Playwright, so selectors, checks and values are answered here by
// Playwright's rules, which differ from Dusk's in places, such as visibility and text matching.
// The driver splices this file into runtime.js where "/* @playwright */" sits, so it shares
// the runtime's helpers ($, until, isVisible...) and runtime.js stays the Dusk/WebDriver core.

    // Playwright selectors, as the Pest adapter sends them: "pw=" then CSS, "nth=N" and
    // internal:text="..." parts chained with " >> ". "pw!=" is strict: more than one match is an error.
    const PLAYWRIGHT = 'pw=';
    const PLAYWRIGHT_STRICT = 'pw!=';

    const isPlaywright = (selector) => selector.startsWith(PLAYWRIGHT) || selector.startsWith(PLAYWRIGHT_STRICT);

    // Splits on ">>" outside quotes and brackets, as a chain's parts may contain either.
    const chainOf = (selector) => {
        const parts = [];
        let [part, quote, depth] = ['', null, 0];

        for (let i = 0; i < selector.length; i++) {
            const char = selector[i];

            if (quote) {
                part += char;

                if (char === '\\') {
                    part += selector[++i] ?? '';
                } else if (char === quote) {
                    quote = null;
                }
            } else if (char === '"' || char === "'") {
                quote = char;
                part += char;
            } else if (char === '[' || char === '(') {
                depth++;
                part += char;
            } else if (char === ']' || char === ')') {
                depth--;
                part += char;
            } else if (depth === 0 && char === '>' && selector[i + 1] === '>') {
                parts.push(part.trim());
                part = '';
                i++;
            } else {
                part += char;
            }
        }

        return [...parts, part.trim()].filter((part) => part !== '');
    };

    // Text as Playwright's text engine reads it: the DOM's text, whitespace collapsed, ignoring
    // what never renders as text, with a button input's value standing in for its text.
    const normalized = (text) => text.replace(/\s+/g, ' ').trim();

    const playwrightText = (el) => {
        if (el instanceof HTMLInputElement && ['button', 'submit', 'reset'].includes(el.type)) {
            return el.value;
        }

        if (['SCRIPT', 'STYLE', 'NOSCRIPT', 'HEAD', 'TEMPLATE'].includes(el.tagName)) {
            return '';
        }

        return el.textContent ?? '';
    };

    // internal:text="Save"s is an exact match, "Save"i (or unquoted) a case-insensitive substring.
    const textMatcher = (body) => {
        const quoted = body.match(/^(".*")([si]?)$/s);
        const needle = normalized(quoted ? JSON.parse(quoted[1]) : body);

        if (quoted && quoted[2] === 's') {
            return (text) => normalized(text) === needle;
        }

        return (text) => normalized(text).toLowerCase().includes(needle.toLowerCase());
    };

    // The deepest elements whose text matches: an element whose child matches on its own gives way to it.
    const byText = (roots, body) => {
        const matches = textMatcher(body);
        const found = [];

        for (const root of roots) {
            const scope = root instanceof Document ? root.documentElement : root;

            for (const el of [scope, ...scope.querySelectorAll('*')]) {
                if (matches(playwrightText(el)) && ![...el.children].some((child) => matches(playwrightText(child)))) {
                    found.push(el);
                }
            }
        }

        return found;
    };

    const inDocumentOrder = (elements) => [...new Set(elements)].sort((a, b) => (a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING ? -1 : 1));

    const playwrightAll = (selector) => {
        let found = [document];

        for (const part of chainOf(selector)) {
            const nth = part.match(/^nth=(-?\d+)$/);

            if (nth) {
                const el = found.at(Number(nth[1]));
                found = el && !(el instanceof Document) ? [el] : [];
            } else if (/^(internal:)?text=/.test(part)) {
                found = inDocumentOrder(byText(found, part.replace(/^(internal:)?text=/, '')));
            } else {
                const css = part.replace(/^css=/, '');
                found = inDocumentOrder(found.flatMap((root) => [...root.querySelectorAll(css)]));
            }
        }

        return found.filter((el) => !(el instanceof Document));
    };

    const playwright$ = (selector) => {
        const strict = selector.startsWith(PLAYWRIGHT_STRICT);
        const query = selector.slice(strict ? PLAYWRIGHT_STRICT.length : PLAYWRIGHT.length);
        const found = playwrightAll(query);

        if (strict && found.length > 1) {
            throw new Error(`strict mode violation: "${query}" resolved to ${found.length} elements`);
        }

        return found[0] ?? null;
    };

    // A checkbox or radio's state, or an ARIA checkbox's, as Playwright reads it.
    const checkedState = (el) => {
        if (el instanceof HTMLInputElement && ['checkbox', 'radio'].includes(el.type)) {
            return el.checked;
        }

        if (['true', 'false'].includes(el.getAttribute('aria-checked'))) {
            return el.getAttribute('aria-checked') === 'true';
        }

        throw new Error('Not a checkbox or radio button');
    };

    // Chooses options as Playwright's selectOption does, once the select and every wanted option are
    // there: by value or label, value, label or index. Returns the values now selected.
    const chooseOptions = async (selector, wanted, timeout) => {
        const matches = (option, index, spec) => (spec.valueOrLabel !== undefined && (option.value === spec.valueOrLabel || option.label === spec.valueOrLabel))
            || (spec.value !== undefined && option.value === spec.value)
            || (spec.label !== undefined && option.label === spec.label)
            || (spec.index !== undefined && index === spec.index);

        const select = await until(() => {
            const el = $(selector);

            if (!el) {
                return null;
            }

            if (!(el instanceof HTMLSelectElement)) {
                throw new Error('Element is not a <select> element');
            }

            const options = [...el.options];

            return !el.disabled && wanted.every((spec) => options.some((option, index) => matches(option, index, spec))) ? el : null;
        }, timeout, () => `waiting for ${selector} to have options ${JSON.stringify(wanted)}`);

        const chosen = [...select.options].filter((option, index) => wanted.some((spec) => matches(option, index, spec)));

        if (select.multiple) {
            [...select.options].forEach((option) => { option.selected = chosen.includes(option); });
        } else if (chosen[0]) {
            select.value = chosen[0].value;
        }

        select.dispatchEvent(new Event('input', { bubbles: true }));
        select.dispatchEvent(new Event('change', { bubbles: true }));

        return [...select.selectedOptions].map((option) => option.value);
    };

    // Playwright sets inputs that have no text to type into (dates, times, colours, ranges) directly.
    // Returns false for any other field, which is typed into with trusted input instead.
    const DIRECT_TYPES = ['date', 'datetime-local', 'month', 'time', 'week', 'color', 'range'];

    const fillDirectly = async (selector, value, timeout) => {
        const el = await until(() => editable(selector), timeout, () => `${selector} is not editable`);

        if (!(el instanceof HTMLInputElement && DIRECT_TYPES.includes(el.type))) {
            return false;
        }

        el.focus();
        el.value = value;

        if (el.value !== value) {
            throw new Error('Malformed value');
        }

        el.dispatchEvent(new Event('input', { bubbles: true }));
        el.dispatchEvent(new Event('change', { bubbles: true }));

        return true;
    };

    // Playwright's serialized values: {v: "null"}, {b: true}, {n: 1}, {s: "a"}, {a: [...]}, {o: [{k, v}]}...
    const serialize = (value, seen = new Set()) => {
        if (value === undefined) return { v: 'undefined' };
        if (value === null) return { v: 'null' };
        if (typeof value === 'boolean') return { b: value };
        if (typeof value === 'string') return { s: value };
        if (typeof value === 'bigint') return { bi: String(value) };

        if (typeof value === 'number') {
            if (Number.isNaN(value)) return { v: 'NaN' };
            if (value === Infinity) return { v: 'Infinity' };
            if (value === -Infinity) return { v: '-Infinity' };
            if (Object.is(value, -0)) return { v: '-0' };

            return { n: value };
        }

        if (value instanceof Date) return { d: value.toJSON() };
        if (value instanceof RegExp) return { r: { p: value.source, f: value.flags } };
        if (value instanceof Error) return { e: { n: value.name, m: value.message, s: value.stack } };

        if (typeof value !== 'object' || value instanceof Node || seen.has(value)) {
            return { v: 'undefined' };
        }

        seen.add(value);

        if (Array.isArray(value) || value instanceof NodeList || value instanceof HTMLCollection) {
            return { a: [...value].map((item) => serialize(item, seen)) };
        }

        return { o: Object.entries(value).map(([k, v]) => ({ k, v: serialize(v, seen) })) };
    };

    const deserialize = (value) => {
        if (!value || typeof value !== 'object') return value;
        if ('v' in value) return { null: null, undefined, NaN, Infinity, '-Infinity': -Infinity, '-0': -0 }[value.v];
        if ('b' in value) return value.b;
        if ('n' in value) return value.n;
        if ('s' in value) return value.s;
        if ('bi' in value) return BigInt(value.bi);
        if ('d' in value) return new Date(value.d);
        if ('a' in value) return value.a.map(deserialize);
        if ('o' in value) return Object.fromEntries(value.o.map(({ k, v }) => [k, deserialize(v)]));

        return undefined;
    };

    const playwrightApi = {
        // A frame method as Playwright answers it, for the Pest adapter. Checks answer at once;
        // reads wait for the element to be attached, up to the timeout, as Playwright's do.
        async playwright(method, selector, args, timeout) {
            const attached = () => found(selector, timeout);

            // Checks answer at once, so let a change in progress finish first, as waits do.
            if (shortTimers.size > 0) {
                await timersRun();
            }

            switch (method) {
                case 'isVisible':
                    return isVisible($(selector));
                case 'isHidden':
                    return !isVisible($(selector));
                case 'querySelector': {
                    const el = $(selector);

                    return el ? remember(el) : null;
                }
                case 'isEnabled':
                    return !(await attached()).matches(':disabled');
                case 'isDisabled':
                    return (await attached()).matches(':disabled');
                case 'isEditable': {
                    const el = await attached();

                    return !el.matches(':disabled') && !el.readOnly;
                }
                case 'isChecked':
                    return checkedState(await attached());
                case 'inputValue': {
                    const el = await attached();

                    if (!(el instanceof HTMLInputElement || el instanceof HTMLTextAreaElement || el instanceof HTMLSelectElement)) {
                        throw new Error('Node is not an <input>, <textarea> or <select> element');
                    }

                    return el.value;
                }
                case 'getAttribute':
                    return (await attached()).getAttribute(args.name);
                case 'textContent':
                    return (await attached()).textContent;
                case 'innerText':
                    return (await attached()).innerText;
                case 'innerHTML':
                    return (await attached()).innerHTML;
                case 'selectOption':
                    return chooseOptions(selector, args.options ?? [], timeout);
                case 'fill':
                    return fillDirectly(selector, args.value, timeout);
                default:
                    throw new Error(`The browser driver doesn't support ${method} yet`);
            }
        },

        // Evaluates as Playwright does: the expression is run, and if it gives a function, that's
        // called with the argument. Values go both ways in Playwright's serialized form.
        async evaluatePlaywright(expression, arg) {
            if (shortTimers.size > 0) {
                await timersRun();
            }

            const source = /^(async\s+)?function[\s(*]/.test(expression.trim()) ? `(${expression})` : expression;
            let value = (0, eval)(source);

            if (typeof value === 'function') {
                value = value(deserialize(arg?.value));
            }

            return serialize(await value);
        },
    };

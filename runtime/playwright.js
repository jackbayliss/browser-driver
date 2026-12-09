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

    // Playwright's CSS reaches into open shadow roots. The page's shadow roots are found again
    // only after the DOM changes or a shadow root is attached, so pages without any pay next to nothing.
    let domChanges = 0;
    let shadowCache = { at: -1, roots: [] };

    new MutationObserver(() => domChanges++).observe(document, { childList: true, subtree: true });

    const nativeAttachShadow = Element.prototype.attachShadow;

    Element.prototype.attachShadow = function (...args) {
        domChanges++;

        return nativeAttachShadow.apply(this, args);
    };

    const shadowRoots = () => {
        if (shadowCache.at !== domChanges) {
            const roots = [];
            const collect = (root) => root.querySelectorAll('*').forEach((el) => {
                if (el.shadowRoot) {
                    roots.push(el.shadowRoot);
                    collect(el.shadowRoot);
                }
            });

            collect(document);
            shadowCache = { at: domChanges, roots };
        }

        return shadowCache.roots;
    };

    // Every element under the root, open shadow roots included.
    const deepAll = (root) => {
        const found = [...root.querySelectorAll('*')];

        for (const shadow of shadowRoots()) {
            if (root instanceof Document ? shadow.host.ownerDocument === root : root.contains(shadow.host)) {
                found.push(...shadow.querySelectorAll('*'));
            }
        }

        return found;
    };

    // The deepest elements whose text matches: an element whose child matches on its own gives way to it.
    const byText = (roots, body) => {
        const matches = textMatcher(body);
        const found = [];

        for (const root of roots) {
            const scope = root instanceof Document ? root.documentElement : root;

            for (const el of [scope, ...deepAll(scope)]) {
                if (matches(playwrightText(el)) && ![...el.children].some((child) => matches(playwrightText(child)))) {
                    found.push(el);
                }
            }
        }

        return found;
    };

    const inDocumentOrder = (elements) => [...new Set(elements)].sort((a, b) => (a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING ? -1 : 1));

    // Every element under the roots, the roots themselves left out.
    const descendants = (roots) => roots.flatMap(deepAll);

    // Splits at a character outside quotes, brackets and parentheses: "," in a selector list.
    const splitTopLevel = (text, separator) => {
        const parts = [];
        let [part, quote, depth] = ['', null, 0];

        for (let i = 0; i < text.length; i++) {
            const char = text[i];

            if (quote) {
                part += char;
                if (char === '\\') part += text[++i] ?? '';
                else if (char === quote) quote = null;
            } else if (char === '"' || char === "'") {
                quote = char;
                part += char;
            } else if (char === '(' || char === '[') {
                depth++;
                part += char;
            } else if (char === ')' || char === ']') {
                depth--;
                part += char;
            } else if (depth === 0 && char === separator) {
                parts.push(part);
                part = '';
            } else {
                part += char;
            }
        }

        return [...parts, part];
    };

    // Playwright's own pseudo-classes, which CSS doesn't know: :has-text("Save") (anywhere inside),
    // :text("Save") and :text-is("Save") (the smallest element with it), and :visible.
    const PSEUDO = /:(has-text|text-is|text|visible)(?:\(\s*("(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*')\s*\))?/;

    const pseudoAt = (css) => {
        let [quote, depth] = [null, 0];

        for (let i = 0; i < css.length; i++) {
            const char = css[i];

            if (quote) {
                if (char === '\\') i++;
                else if (char === quote) quote = null;
            } else if (char === '"' || char === "'") {
                quote = char;
            } else if (char === '(' || char === '[') {
                depth++;
            } else if (char === ')' || char === ']') {
                depth--;
            } else if (depth === 0 && char === ':') {
                const match = css.slice(i).match(PSEUDO);

                if (match && match.index === 0) {
                    return { index: i, match };
                }
            }
        }

        return null;
    };

    const pseudoTest = (name, quoted) => {
        if (name === 'visible') {
            return isVisible;
        }

        const needle = normalized(quoted[0] === "'" ? quoted.slice(1, -1).replace(/\\(.)/g, '$1') : JSON.parse(quoted));
        const loose = (text) => normalized(text).toLowerCase().includes(needle.toLowerCase());
        const matches = name === 'text-is' ? (text) => normalized(text) === needle : loose;

        if (name === 'has-text') {
            return (el) => loose(playwrightText(el));
        }

        return (el) => matches(playwrightText(el)) && ![...el.children].some((child) => matches(playwrightText(child)));
    };

    // A query from an element is scoped to it, so a selector may start with a combinator.
    const query = (root, css) => {
        const trimmed = css.trim();

        if (trimmed === '') {
            return [];
        }

        const scoped = /^[>+~]/.test(trimmed) ? `:scope ${trimmed}` : trimmed;
        const found = [...root.querySelectorAll(root instanceof Document ? scoped.replace(/^:scope\s*/, '') || '*' : scoped)];

        // Inside shadow roots, a selector matches from the top of each root.
        if (/^[>+~]/.test(trimmed)) {
            return found;
        }

        for (const shadow of shadowRoots()) {
            if (root instanceof Document ? shadow.host.ownerDocument === root : root.contains(shadow.host)) {
                found.push(...shadow.querySelectorAll(trimmed));
            }
        }

        return found;
    };

    // CSS, with Playwright's pseudo-classes allowed anywhere a compound selector ends.
    const cssAll = (roots, css) => {
        const results = splitTopLevel(css, ',').flatMap((part) => {
            const found = pseudoAt(part);

            if (!found) {
                return roots.flatMap((root) => query(root, part));
            }

            const left = part.slice(0, found.index);
            const base = left.trim() === '' || /[\s>+~]$/.test(left) ? `${left}*` : left;
            let elements = roots.flatMap((root) => query(root, base)).filter(pseudoTest(found.match[1], found.match[2]));
            let rest = part.slice(found.index + found.match[0].length);

            // More of the same compound selector: filter by it, then carry on from what's left.
            while (rest !== '' && !/^[\s>+~]/.test(rest)) {
                const next = pseudoAt(rest);

                if (next && next.index === 0) {
                    elements = elements.filter(pseudoTest(next.match[1], next.match[2]));
                    rest = rest.slice(next.match[0].length);
                    continue;
                }

                const end = next ? next.index : (rest.search(/[\s>+~]/) + 1 || rest.length + 1) - 1;
                const compound = rest.slice(0, end);
                elements = elements.filter((el) => el.matches(compound));
                rest = rest.slice(end);
            }

            return rest.trim() === '' ? elements : cssAll(elements, `:scope${rest}`);
        });

        return inDocumentOrder(results);
    };

    // [name="value"s] is an exact match of an attribute, [name="value"i] (or unquoted) a
    // case-insensitive substring, and [name=/pattern/flags] a regular expression.
    const valueMatcher = (spec) => {
        const regex = spec.match(/^\/(.*)\/([a-z]*)$/s);

        if (regex) {
            const pattern = new RegExp(regex[1], regex[2]);

            return (text) => pattern.test(text);
        }

        const quoted = spec.match(/^(".*")([si]?)$/s);
        const needle = quoted ? JSON.parse(quoted[1]) : spec;

        if (quoted && quoted[2] === 's') {
            return (text) => normalized(text) === normalized(needle);
        }

        return (text) => normalized(text).toLowerCase().includes(normalized(needle).toLowerCase());
    };

    const attributesOf = (spec) => [...spec.matchAll(/\[([\w-]+)(?:=("(?:\\.|[^"\\])*"[si]?|\/(?:\\.|[^/\\])*\/[a-z]*|[^\]]*))?\]/g)]
        .map(([, name, value]) => ({ name, value }));

    const byAttribute = (roots, spec) => {
        const [{ name, value }] = attributesOf(spec);
        const matches = valueMatcher(value);

        return descendants(roots).filter((el) => el.hasAttribute(name) && matches(el.getAttribute(name)));
    };

    const labelTextsOf = (el) => {
        const texts = [];

        if (el.labels) {
            texts.push(...[...el.labels].map((label) => label.textContent ?? ''));
        }

        if (el.hasAttribute('aria-labelledby')) {
            texts.push(el.getAttribute('aria-labelledby').split(/\s+/).map((id) => el.ownerDocument.getElementById(id)?.textContent ?? '').join(' '));
        }

        if (el.hasAttribute('aria-label')) {
            texts.push(el.getAttribute('aria-label'));
        }

        return texts;
    };

    const byLabel = (roots, spec) => {
        const matches = valueMatcher(spec);

        return descendants(roots).filter((el) => labelTextsOf(el).some(matches));
    };

    // ARIA roles, explicit or implied by the element, as getByRole() looks them up.
    const implicitRole = (el) => {
        const tag = el.tagName.toLowerCase();
        const type = (el.getAttribute('type') ?? '').toLowerCase();

        switch (tag) {
            case 'a': case 'area': return el.hasAttribute('href') ? 'link' : null;
            case 'button': return 'button';
            case 'input':
                if (['button', 'submit', 'reset', 'image'].includes(type)) return 'button';
                if (type === 'checkbox') return 'checkbox';
                if (type === 'radio') return 'radio';
                if (type === 'range') return 'slider';
                if (type === 'number') return 'spinbutton';
                if (type === 'search') return el.hasAttribute('list') ? 'combobox' : 'searchbox';
                if (['', 'text', 'email', 'tel', 'url', 'password'].includes(type)) return el.hasAttribute('list') ? 'combobox' : (type === 'password' ? null : 'textbox');
                return null;
            case 'textarea': return 'textbox';
            case 'select': return el.multiple || el.size > 1 ? 'listbox' : 'combobox';
            case 'option': return 'option';
            case 'h1': case 'h2': case 'h3': case 'h4': case 'h5': case 'h6': return 'heading';
            case 'img': return el.getAttribute('alt') === '' ? 'presentation' : 'img';
            case 'ul': case 'ol': case 'menu': return 'list';
            case 'li': return 'listitem';
            case 'table': return 'table';
            case 'tr': return 'row';
            case 'td': return 'cell';
            case 'th': return 'columnheader';
            case 'thead': case 'tbody': case 'tfoot': return 'rowgroup';
            case 'nav': return 'navigation';
            case 'main': return 'main';
            case 'header': return 'banner';
            case 'footer': return 'contentinfo';
            case 'aside': return 'complementary';
            case 'article': return 'article';
            case 'form': return 'form';
            case 'dialog': return 'dialog';
            case 'hr': return 'separator';
            case 'fieldset': return 'group';
            case 'progress': return 'progressbar';
            case 'meter': return 'meter';
            case 'section': return el.hasAttribute('aria-label') || el.hasAttribute('aria-labelledby') ? 'region' : null;
            case 'summary': return 'button';
            default: return null;
        }
    };

    const roleOf = (el) => (el.getAttribute('role') ?? '').trim().split(/\s+/)[0] || implicitRole(el);

    const accessibleName = (el) => {
        const labelled = labelTextsOf(el).find((text) => normalized(text) !== '');

        if (labelled !== undefined) return normalized(labelled);
        if (el instanceof HTMLInputElement && ['button', 'submit', 'reset'].includes(el.type)) return el.value || (el.type === 'submit' ? 'Submit' : '');
        if (el instanceof HTMLInputElement && el.type === 'image') return el.alt || el.value || '';
        if (el instanceof HTMLImageElement) return normalized(el.alt ?? '');
        if (el instanceof HTMLInputElement || el instanceof HTMLTextAreaElement || el instanceof HTMLSelectElement) return normalized(el.title || el.placeholder || '');

        return normalized(el.innerText ?? el.textContent ?? '') || normalized(el.title ?? '');
    };

    const byRole = (roots, spec) => {
        const role = spec.match(/^[\w-]+/)[0].toLowerCase();
        const options = Object.fromEntries(attributesOf(spec.slice(role.length)).map(({ name, value }) => [name, value ?? 'true']));
        const name = options.name !== undefined ? valueMatcher(options.name) : null;
        const flag = (key, read) => options[key] === undefined || String(read()) === options[key].replace(/^"|"$/g, '');

        return descendants(roots).filter((el) => roleOf(el) === role
            && (options['include-hidden'] === 'true' || isVisible(el))
            && (!name || name(accessibleName(el)))
            && flag('checked', () => el.checked ?? el.getAttribute('aria-checked') === 'true')
            && flag('disabled', () => el.disabled ?? el.getAttribute('aria-disabled') === 'true')
            && flag('selected', () => el.selected ?? el.getAttribute('aria-selected') === 'true')
            && flag('expanded', () => el.getAttribute('aria-expanded') === 'true')
            && flag('pressed', () => el.getAttribute('aria-pressed') === 'true')
            && flag('level', () => Number(el.getAttribute('aria-level') ?? el.tagName.slice(1))));
    };

    const playwrightAll = (selector, from = [document]) => {
        let found = from;

        for (const part of chainOf(selector)) {
            const nth = part.match(/^nth=(-?\d+)$/);
            const engine = part.match(/^(internal:[\w-]+|text|css|xpath)=(.*)$/s);

            if (nth) {
                const el = found.at(Number(nth[1]));
                found = el && !(el instanceof Document) ? [el] : [];
            } else if (part === 'visible=true' || part === 'internal:visible=true') {
                found = found.filter(isVisible);
            } else if (engine && ['text', 'internal:text'].includes(engine[1])) {
                found = inDocumentOrder(byText(found, engine[2]));
            } else if (engine && engine[1] === 'internal:has-text') {
                const matches = textMatcher(engine[2]);
                found = found.filter((el) => matches(playwrightText(el)));
            } else if (engine && engine[1] === 'internal:has-not-text') {
                const matches = textMatcher(engine[2]);
                found = found.filter((el) => !matches(playwrightText(el)));
            } else if (engine && ['internal:attr', 'internal:testid'].includes(engine[1])) {
                found = inDocumentOrder(byAttribute(found, engine[2]));
            } else if (engine && engine[1] === 'internal:label') {
                found = inDocumentOrder(byLabel(found, engine[2]));
            } else if (engine && engine[1] === 'internal:role') {
                found = inDocumentOrder(byRole(found, engine[2]));
            } else if (engine && engine[1] === 'internal:has') {
                const inner = JSON.parse(engine[2]);
                found = found.filter((el) => playwrightAll(inner, [el]).length > 0);
            } else if (engine && engine[1] === 'internal:has-not') {
                const inner = JSON.parse(engine[2]);
                found = found.filter((el) => playwrightAll(inner, [el]).length === 0);
            } else if (engine && engine[1] === 'internal:and') {
                const other = new Set(playwrightAll(JSON.parse(engine[2])));
                found = found.filter((el) => other.has(el));
            } else if (engine && engine[1] === 'internal:or') {
                found = inDocumentOrder([...found, ...playwrightAll(JSON.parse(engine[2]))]);
            } else if ((engine && engine[1] === 'xpath') || part.startsWith('//') || part.startsWith('..')) {
                const expression = engine ? engine[2] : part;
                found = inDocumentOrder(found.flatMap((root) => {
                    const result = document.evaluate(expression, root, null, XPathResult.ORDERED_NODE_SNAPSHOT_TYPE, null);

                    return Array.from({ length: result.snapshotLength }, (_, i) => result.snapshotItem(i)).filter((node) => node instanceof Element);
                }));
            } else if (engine && engine[1].startsWith('internal:')) {
                throw new Error(`The browser driver doesn't support Playwright's ${engine[1]} selectors yet`);
            } else {
                found = cssAll(found, engine && engine[1] === 'css' ? engine[2] : part);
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

    // Values handed out by evaluateHandle, by number, until they're disposed.
    const values = new Map();
    let nextValue = 1;

    // Playwright's element states, as waitForElementState() and waitFor() wait for them.
    const inState = (el, state) => {
        switch (state) {
            case 'attached': return Boolean(el?.isConnected);
            case 'detached': return !el?.isConnected;
            case 'visible': return isVisible(el);
            case 'hidden': return !isVisible(el);
            case 'enabled': return Boolean(el) && !el.matches(':disabled');
            case 'disabled': return Boolean(el) && el.matches(':disabled');
            case 'editable': return Boolean(el) && !el.matches(':disabled') && !el.readOnly;
            case 'stable': return isVisible(el) && !isAnimating(el);
            default: throw new Error(`Unknown element state "${state}"`);
        }
    };

    // A Playwright URL pattern: a string with * (no slashes) and ** (anything) glob wildcards.
    const urlMatches = (url, pattern) => {
        if (!pattern.includes('*')) {
            return url === pattern || url === new URL(pattern, location.href).href;
        }

        const source = pattern.split(/(\*\*|\*)/).map((part) => part === '**' ? '.*' : part === '*' ? '[^/]*' : part.replace(/[.+?^${}()|[\]\\]/g, '\\$&')).join('');

        return new RegExp(`^${source}$`).test(url);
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
                case 'querySelectorAll':
                    return $$(selector).map(remember);
                case 'waitForSelector': {
                    const state = args.state ?? 'visible';
                    const el = await until(() => {
                        const el = $(selector);

                        return inState(el, state) ? { el } : null;
                    }, timeout, () => `waiting for ${selector.replace(/^pw!?=/, '')} to be ${state}`);

                    return el.el && el.el.isConnected ? remember(el.el) : null;
                }
                case 'waitForElementState':
                    await until(() => inState($(selector), args.state), timeout, () => `waiting for ${selector} to be ${args.state}`);

                    return null;
                case 'focus':
                    (await attached()).focus();

                    return null;
                case 'selectText':
                    focusAndSelect(await attached());

                    return null;
                case 'scrollIntoViewIfNeeded': {
                    const el = await attached();
                    const rect = el.getBoundingClientRect();

                    if (rect.top < 0 || rect.left < 0 || rect.bottom > innerHeight || rect.right > innerWidth) {
                        el.scrollIntoView({ block: 'center', inline: 'center', behavior: 'instant' });
                    }

                    return null;
                }
                case 'boundingBox': {
                    const el = await attached();

                    if (!isVisible(el)) {
                        return null;
                    }

                    const { x, y, width, height } = el.getBoundingClientRect();

                    return { x, y, width, height };
                }
                case 'dispatchEvent': {
                    const el = await attached();
                    el.dispatchEvent(new Event(args.type, { bubbles: true, cancelable: true, composed: true }));

                    return null;
                }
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

        // As evaluatePlaywright, but the value is kept in the page and handed out by number. An
        // element comes back as an element handle the driver can act on.
        async evaluatePlaywrightHandle(expression, arg) {
            const source = /^(async\s+)?function[\s(*]/.test(expression.trim()) ? `(${expression})` : expression;
            let value = (0, eval)(source);

            if (typeof value === 'function') {
                value = await value(deserialize(arg?.value));
            }

            value = await value;

            if (value instanceof Element) {
                return { element: remember(value) };
            }

            values.set(nextValue, value);

            return { value: nextValue++ };
        },

        // Calls a function with every element the selector finds, as Locator.evaluateAll() does.
        async evalOnSelectorAll(selector, expression, arg) {
            const source = /^(async\s+)?function[\s(*]/.test(expression.trim()) ? `(${expression})` : expression;

            return serialize(await (0, eval)(source)($$(selector), deserialize(arg?.value)));
        },

        jsonValue: (id) => serialize(values.get(id)),

        dispose: (id) => values.delete(id),

        // Waits for a function, or an expression, to give something truthy.
        async waitForPlaywright(expression, arg, timeout) {
            const source = /^(async\s+)?function[\s(*]/.test(expression.trim()) || /=>/.test(expression) ? `(${expression})` : expression;
            const check = () => {
                const value = (0, eval)(source);

                return typeof value === 'function' ? value(deserialize(arg?.value)) : value;
            };

            await until(check, timeout, () => `waiting for ${expression} to be truthy`);

            return null;
        },

        async waitForUrl(pattern, timeout) {
            await until(() => urlMatches(location.href, pattern), timeout, () => `waiting for the URL to be ${pattern}, it's ${location.href}`);

            return null;
        },

        // Replaces the document, as Playwright's setContent() does.
        setContent(html) {
            document.open();
            document.write(html);
            document.close();

            return null;
        },

        addStyleTag(content) {
            const style = document.createElement('style');
            style.textContent = content;
            (document.head ?? document.documentElement).appendChild(style);

            return null;
        },
    };

@extends('scenarios.layout')

@section('title', 'Dusk API')

@section('content')
    <h1>Dusk API</h1>

    <p><a href="/s1">Go to S1</a></p>

    <p>Tab <span id="tab">{{ request('tab', 1) }}</span> <button id="push" type="button">Next tab</button></p>

    <p><input id="keys" autocomplete="off"> Last key: <span id="last-key">none</span></p>

    <div id="modal">A modal, closed with escape</div>

    <form id="one" onsubmit="return false">
        <button type="button" data-form="one">Save</button>
    </form>

    <form id="two" onsubmit="return false">
        <input name="email">
        <button type="button" data-form="two">Save</button>
        <p>Only in two</p>
    </form>

    <p>Saved: <span id="saved">nothing</span></p>

    <label><input type="checkbox" name="terms"> Terms</label>
    <label><input type="radio" name="size" value="s"> Small</label>
    <label><input type="radio" name="size" value="m"> Medium</label>
    <select name="color">
        <option value="red">Red</option>
        <option value="blue">Blue</option>
    </select>

    <p dusk="greeting">Hello Dusk</p>

    <div id="attrs" data-state="ready" aria-label="Things" class="alpha beta" title="Some title">Attributes</div>
    <p id="empty"></p>
    <p><button id="enable" type="button">Enable later</button> <button id="later" type="button" disabled>Later</button></p>
    <p><input type="file" name="upload" id="upload"> <span id="upload-name"></span></p>
    <p><a href="#section" id="jump">Jump</a> <button id="reload" type="button" onclick="location.reload()">Reload</button></p>
    <textarea name="notes" id="notes"></textarea>
    <p id="section">Section</p>

    <p>
        <button id="alert" type="button" onclick="alert('Hello alert')">Alert</button>
        <button id="confirm" type="button" onclick="document.getElementById('dialog-result').textContent = confirm('Sure?') ? 'yes' : 'no'">Confirm</button>
        <button id="prompt" type="button" onclick="document.getElementById('dialog-result').textContent = prompt('Name?') ?? 'cancelled'">Prompt</button>
        <span id="dialog-result">none</span>
    </p>

    <div id="mouse-target" style="width: 200px; height: 40px; background: #eee">Mouse</div>
    <span id="mouse-log">none</span>

    <div style="display: flex; gap: 100px; margin: 1rem 0">
        <div id="drag-handle" style="width: 40px; height: 40px; background: #cde">Drag</div>
        <div id="drop" style="width: 80px; height: 40px; background: #dec">Drop</div>
    </div>
    <span id="drag-log">none</span>

    <div id="hidden-display" style="display: none">Hidden by display</div>
    <div id="hidden-visibility" style="visibility: hidden">Hidden by visibility</div>
    <div style="opacity: 0"><span id="hidden-opacity">Hidden by opacity</span></div>
    <p><button id="hide" type="button" onclick="document.getElementById('to-hide').style.display = 'none'">Hide</button> <span id="to-hide">Soon hidden</span></p>

    <p><input id="typed" autocomplete="off"> Last keyup: <span id="keyup-log">none</span></p>
    <select name="sizes" multiple>
        <option value="s">S</option>
        <option value="m" disabled>M</option>
        <option value="l">L</option>
    </select>
    <p><button id="busy" type="button">Busy</button> <span id="busy-log">idle</span></p>
    <p><a href="/s1?hidden" style="display: none">Docs</a> <a href="/s1?docs">Docs</a> <a href="/s1" style="display: none">Secret</a></p>
    <p id="lines">Hello<br>World</p>

    <iframe id="frame" src="/s1" style="width: 400px; height: 200px"></iframe>
@endsection

@push('scripts')
    <script>
        const tab = document.getElementById('tab');

        document.getElementById('push').addEventListener('click', () => {
            const next = Number(tab.textContent) + 1;
            history.pushState({ tab: next }, '', `/api?tab=${next}`);
            tab.textContent = next;
        });

        addEventListener('popstate', () => {
            tab.textContent = new URLSearchParams(location.search).get('tab') ?? 1;
        });

        document.getElementById('keys').addEventListener('keydown', (event) => {
            const modifiers = ['shift', 'ctrl', 'alt', 'meta'].filter((name) => event[`${name}Key`]);
            document.getElementById('last-key').textContent = [...modifiers, event.key].join('+');
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                document.getElementById('modal')?.remove();
            }
        });

        const mouse = document.getElementById('mouse-target');
        const log = (text) => document.getElementById('mouse-log').textContent = text;
        mouse.addEventListener('mouseover', () => log('over'));
        // Left button only: the right button's contextmenu comes before its mouseup on Linux and
        // macOS but after it on Windows, so logging every button would make the order matter.
        mouse.addEventListener('mousedown', (event) => event.button === 0 && log('down'));
        mouse.addEventListener('mouseup', (event) => event.button === 0 && log('up'));
        mouse.addEventListener('click', (event) => event.ctrlKey || event.metaKey ? log('ctrl-click') : null);
        mouse.addEventListener('dblclick', () => log('double'));
        mouse.addEventListener('contextmenu', (event) => { event.preventDefault(); log('right'); });

        let dragStart = null;
        document.getElementById('drag-handle').addEventListener('mousedown', (event) => dragStart = [event.clientX, event.clientY]);
        document.addEventListener('mouseup', (event) => {
            if (!dragStart) return;
            const drop = document.getElementById('drop').getBoundingClientRect();
            const inside = event.clientX >= drop.left && event.clientX <= drop.right && event.clientY >= drop.top && event.clientY <= drop.bottom;
            document.getElementById('drag-log').textContent = inside ? 'dropped' : `moved ${Math.round(event.clientX - dragStart[0])},${Math.round(event.clientY - dragStart[1])}`;
            dragStart = null;
        });

        document.getElementById('typed').addEventListener('keyup', (event) => document.getElementById('keyup-log').textContent = event.key);

        document.getElementById('busy').addEventListener('click', (event) => {
            event.target.disabled = true;
            setTimeout(() => {
                event.target.disabled = false;
                document.getElementById('busy-log').textContent = 'done';
            }, 300);
        });

        document.getElementById('enable').addEventListener('click', () => {
            setTimeout(() => document.getElementById('later').disabled = false, 200);
        });

        document.getElementById('upload').addEventListener('change', (event) => {
            document.getElementById('upload-name').textContent = event.target.files[0]?.name ?? '';
        });

        document.querySelectorAll('[data-form]').forEach((button) => button.addEventListener('click', () => {
            document.getElementById('saved').textContent = button.dataset.form;
        }));
    </script>
@endpush

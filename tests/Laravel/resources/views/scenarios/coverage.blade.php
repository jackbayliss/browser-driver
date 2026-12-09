@extends('scenarios.layout')

@section('title', 'Coverage')

@section('content')
    <h1>Coverage</h1>

    <p>Tab <span id="tab">{{ request()->route('tab', 'none') }}</span> <a id="to-tab" href="/coverage/two">To tab two</a></p>

    <form onsubmit="return false">
        <input name="name" id="name" value="Taylor" autocomplete="off">
        <label><input type="checkbox" name="mixed" id="mixed" value="yes" indeterminate="true"> Mixed</label>
        <select name="flavour" id="flavour">
            <option value="oat">Oat</option>
            <option value="choc">Chocolate</option>
        </select>
        <button id="value-button" type="button" value="go">Go</button>
        <button id="disable-target" type="button">Disabled soon</button>
    </form>

    <div dusk="vue" id="vue">A Vue component</div>

    <p>
        <button id="appear" type="button">Appear</button>
        <button id="disable" type="button">Disable</button>
        <span id="status" data-state="idle">idle</span>
    </p>

    <div id="slot"></div>

    <div id="point" style="position: absolute; left: 300px; top: 420px; width: 100px; height: 50px; background: #eee">Point</div>
    <span id="point-log">none</span>

    <div id="dragger" style="position: absolute; left: 600px; top: 420px; width: 40px; height: 40px; background: #cde">Drag</div>
    <span id="drag-log">none</span>
@endsection

@push('scripts')
    <script>
        // Dusk reads the attribute; the property is what the browser shows.
        document.getElementById('mixed').indeterminate = true;

        // Dusk's Vue assertions read a component off the element's __vue__.
        document.getElementById('vue').__vue__ = { name: 'Taylor', tags: ['laravel', 'dusk'] };

        console.error('coverage page loaded');

        document.getElementById('appear').addEventListener('click', () => setTimeout(() => {
            document.getElementById('slot').innerHTML =
                '<div id="late"><span>Hello late</span> <button id="late-button" type="button">Late</button> <input name="late-field"></div>';
            document.getElementById('late-button').addEventListener('click', () => document.getElementById('status').textContent = 'late clicked');

            document.getElementById('vue').__vue__.name = 'Otwell';
            document.getElementById('status').dataset.state = 'ready';
            document.getElementById('status').textContent = 'ready';
            document.dispatchEvent(new Event('coverage-ready'));
        }, 300));

        document.getElementById('disable').addEventListener('click', () => setTimeout(() => {
            document.getElementById('disable-target').disabled = true;
        }, 300));

        document.getElementById('point').addEventListener('click', () => document.getElementById('point-log').textContent = 'clicked');

        // Drags move the box with the mouse, and report how far it went.
        const dragger = document.getElementById('dragger');
        let start = null;

        dragger.addEventListener('mousedown', (e) => start = { x: e.clientX, y: e.clientY });
        document.addEventListener('mouseup', (e) => {
            if (start) {
                document.getElementById('drag-log').textContent = `${Math.round(e.clientX - start.x)},${Math.round(e.clientY - start.y)}`;
                start = null;
            }
        });
    </script>
@endpush

@extends('scenarios.layout')

@section('title', 'Waits')

@section('content')
    <h1>Waits</h1>

    <p><button id="start" type="button">Start</button></p>

    <div id="slot"></div>
    <div id="leaving">Leaving soon</div>
    <p id="status" data-state="idle">idle</p>

    <p><button id="opens" type="button" disabled>Opens</button> <button id="shuts" type="button">Shuts</button></p>

    <div dusk="vue" id="vue">A Vue component</div>
@endsection

@push('scripts')
    <script>
        const vue = document.getElementById('vue');
        vue.__vue__ = { state: 'idle' };

        // Everything changes a moment after the click, so each wait really has to wait.
        document.getElementById('start').addEventListener('click', () => setTimeout(() => {
            document.getElementById('slot').innerHTML =
                '<div id="late"><span>Arrived late</span> <a href="/s1">Late link</a> <input name="late-field"></div>';
            document.getElementById('leaving').remove();
            document.getElementById('status').textContent = 'finished';
            document.getElementById('status').dataset.state = 'done';
            document.getElementById('opens').disabled = false;
            document.getElementById('shuts').disabled = true;
            vue.__vue__.state = 'done';
            history.pushState({}, '', '/coverage/done');
            document.dispatchEvent(new Event('finished'));
        }, 300));
    </script>
@endpush

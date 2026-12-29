@extends('scenarios.layout')

@section('title', 'Actions')

@section('content')
    <p>Last click: <span id="clicked">none</span></p>

    <p><button id="hidden" type="button" style="display: none">Hidden button</button></p>
    <p><button id="disabled" type="button" disabled>Disabled button</button></p>

    <div style="position: relative; width: 200px; height: 40px">
        <button id="covered" type="button" style="width: 200px; height: 40px">Covered button</button>
        <div id="cover" style="position: absolute; inset: 0; background: rgba(0, 0, 0, .2)"></div>
    </div>

    <p><button id="below" type="button" style="margin-top: 3000px">Far below</button></p>
@endsection

@push('scripts')
    <script>
        document.addEventListener('click', (event) => document.getElementById('clicked').textContent = event.target.id);
    </script>
@endpush

@extends('scenarios.layout')

@section('title', 'Assertions')

@section('content')
    <h1 id="heading">Assertions</h1>

    <div id="box" data-state="ready" aria-label="Things" class="alpha beta">Some content</div>
    <p id="blank"></p>
    <ul><li class="item">One</li><li class="item">Two</li></ul>
    <div id="hidden" style="display: none">Hidden text</div>

    <p><a href="/s1">Visible link</a> <a href="/s1" style="display: none">Hidden link</a></p>

    <form onsubmit="return false">
        <input name="name" id="name" value="Taylor" autocomplete="off">
        <label><input type="checkbox" name="on" checked> On</label>
        <label><input type="checkbox" name="off"> Off</label>
        <label><input type="checkbox" name="mixed" id="mixed" value="yes" indeterminate="true"> Mixed</label>
        <label><input type="radio" name="size" value="s" checked> Small</label>
        <label><input type="radio" name="size" value="m"> Medium</label>
        <select name="color">
            <option value="red" selected>Red</option>
            <option value="blue">Blue</option>
        </select>
        <input name="locked" disabled>
        <button id="go" type="button" value="go">Go</button>
        <button id="stop" type="button" disabled>Stop</button>
        <input name="focused" id="focused">
    </form>

    <div dusk="vue" id="vue">A Vue component</div>
    <p id="section">Section</p>
@endsection

@push('scripts')
    <script>
        // Dusk reads the attribute; the property is what the browser shows.
        document.getElementById('mixed').indeterminate = true;

        // Dusk's Vue assertions read a component off the element's __vue__.
        document.getElementById('vue').__vue__ = { name: 'Taylor', tags: ['laravel', 'dusk'] };

        document.getElementById('focused').focus();
    </script>
@endpush

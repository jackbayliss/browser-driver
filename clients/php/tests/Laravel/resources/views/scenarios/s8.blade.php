@extends('scenarios.layout')

@section('title', 'S8')

@section('content')
    <h1>Counter</h1>
    <button id="inc" type="button">Increment</button>
    <span id="count">0</span>
@endsection

@push('scripts')
    <script>
        const count = document.getElementById('count');

        document.getElementById('inc').addEventListener('click', () => {
            count.textContent = Number(count.textContent) + 1;
        });
    </script>
@endpush

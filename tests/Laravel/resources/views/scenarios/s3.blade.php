@extends('scenarios.layout')

@section('title', 'S3')

@section('content')
    <h1>Search</h1>
    <input id="q" type="search" autocomplete="off">
    <ul id="results"></ul>
@endsection

@push('scripts')
    <script>
        const ajaxDelay = new URLSearchParams(location.search).get('ajax') ?? 0;
        const results = document.getElementById('results');
        let timer;

        document.getElementById('q').addEventListener('input', (event) => {
            clearTimeout(timer);

            timer = setTimeout(async () => {
                const query = encodeURIComponent(event.target.value);
                const items = await (await fetch(`/s3/search?q=${query}&delay=${ajaxDelay}`)).json();

                results.replaceChildren(...items.map((item) => {
                    const li = document.createElement('li');
                    li.className = 'result';
                    li.textContent = item;
                    return li;
                }));
            }, 100);
        });
    </script>
@endpush

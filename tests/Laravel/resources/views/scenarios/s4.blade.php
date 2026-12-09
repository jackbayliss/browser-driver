@extends('scenarios.layout')

@section('title', 'S4')

@section('content')
    <h1>Dialog</h1>
    <button id="open" type="button">Open dialog</button>
@endsection

@push('scripts')
    <script>
        document.getElementById('open').addEventListener('click', () => {
            const dialog = document.createElement('div');
            dialog.className = 'dialog';
            dialog.dataset.state = 'opening';
            dialog.innerHTML = '<h2 class="dialog-title">Confirm order</h2><p>Order 1042 is ready.</p><button id="close" type="button">Close</button>';
            document.body.append(dialog);

            dialog.addEventListener('transitionend', () => dialog.dataset.state = 'open', { once: true });
            dialog.offsetWidth; // Force a reflow so the transition runs.
            dialog.classList.add('is-visible');

            dialog.querySelector('#close').addEventListener('click', () => {
                dialog.dataset.state = 'closing';
                dialog.addEventListener('transitionend', () => dialog.remove(), { once: true });
                dialog.classList.remove('is-visible');
            });
        });
    </script>
@endpush

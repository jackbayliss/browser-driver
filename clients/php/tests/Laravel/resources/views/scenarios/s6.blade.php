@extends('scenarios.layout')

@section('title', 'S6')

@section('content')
    <h1>Long form</h1>
    <form method="POST" action="/s6">
        @csrf
        @for ($i = 1; $i <= 20; $i++)
            <p>
                <label for="f{{ $i }}">Field {{ $i }}</label>
                <input id="f{{ $i }}" name="f{{ $i }}" value="{{ old("f{$i}") }}">
                @error("f{$i}")
                    <span class="error" id="error-f{{ $i }}">{{ $message }}</span>
                @enderror
            </p>
        @endfor
        <button id="submit" type="submit">Save</button>
    </form>
@endsection

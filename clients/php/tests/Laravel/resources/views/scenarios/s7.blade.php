@extends('scenarios.layout')

@section('title', 'S7')

@section('content')
    <h1>Big table</h1>
    <table>
        <tbody>
            @for ($i = 1; $i <= 500; $i++)
                <tr><td>Row {{ $i }}</td><td>Value {{ $i * 7 }}</td></tr>
            @endfor
        </tbody>
    </table>
@endsection

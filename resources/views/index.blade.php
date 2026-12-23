@extends('countersign::layout')

@section('title', 'Waiting for you')

@section('content')
    <h1 style="margin-bottom: 1rem">Waiting for you</h1>

    @if ($requests->isEmpty())
        <div class="sheet empty">
            <h2>Nothing needs your signature</h2>
            <p class="muted">When an AI agent wants to do something you can approve, it will appear here.</p>
        </div>
    @else
        @include('countersign::list', ['showStatus' => false])
    @endif
@endsection

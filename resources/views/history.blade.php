@extends('countersign::layout')

@section('title', 'History')

@section('content')
    <h1 style="margin-bottom: 1rem">History</h1>

    @if ($requests->isEmpty())
        <div class="sheet empty">
            <h2>No requests yet</h2>
            <p class="muted">Every action an AI agent asks to perform with a guarded tool is recorded here.</p>
        </div>
    @else
        @include('countersign::list', ['showStatus' => true])

        <div class="pages">
            @if ($requests->previousPageUrl()) <a href="{{ $requests->previousPageUrl() }}">Newer</a> @endif
            @if ($requests->nextPageUrl()) <a href="{{ $requests->nextPageUrl() }}">Older</a> @endif
        </div>
    @endif
@endsection

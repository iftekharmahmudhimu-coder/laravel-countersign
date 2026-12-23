@extends('countersign::layout')
@use('Countersign\Facades\Countersign')
@use('Countersign\Support\VisibleText')
@use('Illuminate\Support\Str')

@php
    $title = VisibleText::of($approval->summary ?? 'Run the "'.$approval->tool.'" tool');
    $outcome = $approval->outcomeReason();
    $when = fn ($date) => $date->toDayDateTimeString().' '.$date->tzName;
@endphp

@section('title', $title)

@section('content')
    <article class="sheet">
        <header class="part">
            <p class="status status-{{ $approval->status->value }}">{{ $approval->status->label() }}</p>
            <h1>{{ $title }}</h1>
            @if ($approval->reason)
                <p style="margin-top: .5rem">{{ VisibleText::of($approval->reason) }}</p>
            @endif
            @if ($outcome)
                <p style="margin-top: .5rem"><strong>Outcome:</strong> {{ VisibleText::of($outcome) }}</p>
            @endif
        </header>

        <section class="part">
            <dl class="facts">
                @if ($approval->requester())
                    <dt>Requested by</dt>
                    <dd>{{ VisibleText::of(Countersign::describe($approval->requester())) }}</dd>
                @endif
                <dt>{{ $approval->agent ? 'Agent' : 'Source' }}</dt>
                <dd>{{ $approval->agent ? Str::headline(class_basename($approval->agent)) : ($approval->source === 'mcp' ? 'MCP client' : 'AI agent') }}</dd>
                <dt>Requested</dt>
                <dd><time datetime="{{ $approval->created_at->toIso8601String() }}">{{ $when($approval->created_at) }}</time></dd>
                @if ($approval->status->isOpen() && $approval->expires_at)
                    <dt>{{ $approval->isPending() ? 'Expires' : 'Must be used by' }}</dt>
                    <dd><time datetime="{{ $approval->expires_at->toIso8601String() }}">{{ $when($approval->expires_at) }}</time> ({{ $approval->expires_at->diffForHumans() }})</dd>
                @endif
            </dl>
        </section>

        <section class="part">
            <h2>What will run: {{ VisibleText::of($approval->tool) }}</h2>
            @if ($approval->arguments === [])
                <p class="muted">This tool takes no arguments.</p>
            @else
                <dl class="facts args">
                    @foreach ($approval->arguments as $name => $value)
                        <dt>{{ VisibleText::of((string) $name) }}</dt>
                        @if (in_array((string) $name, $approval->concealed, true))
                            <dd class="hidden">Hidden from reviewers</dd>
                        @else
                            <dd>{{ $value === '' ? '(empty)' : VisibleText::of($value) }}</dd>
                        @endif
                    @endforeach
                </dl>
                <p class="muted small" style="margin-top: 1rem">An AI model wrote these values. Approval covers exactly these values, once.</p>
            @endif
        </section>

        <section class="part">
            <h2>Signatures</h2>
            @foreach ($approval->stages as $index => $stage)
                @php($signed = $approval->signatures($index)->values())
                <div class="stage">
                    <p class="small muted">
                        @if (count($approval->stages) > 1) Step {{ $index + 1 }}: @endif
                        {{ $stage['count'] }} {{ Str::plural('person', $stage['count']) }} who can {{ Str::of($stage['ability'])->replace(['-', '_', '.'], ' ')->lower() }}
                    </p>
                    <div class="lines">
                        @for ($i = 0; $i < $stage['count']; $i++)
                            <div>
                                @if ($entry = $signed->get($i))
                                    <div class="line"><b>{{ VisibleText::of(Countersign::describe($entry->actor())) }}</b></div>
                                    <div class="under small muted">
                                        {{ $when(\Carbon\CarbonImmutable::parse($entry->recorded_at)->setTimezone(config('app.timezone'))) }}
                                    </div>
                                @else
                                    <div class="line open">{{ $approval->isPending() ? ($index > $approval->stage ? 'After the previous step' : 'Not signed yet') : 'Not signed' }}</div>
                                @endif
                            </div>
                        @endfor
                    </div>
                </div>
            @endforeach
            @if ($approval->escalated_at)
                <p class="small muted" style="margin-top: 1rem">Escalated: people who can {{ Str::of((string) $approval->escalate_to)->replace(['-', '_', '.'], ' ')->lower() }} may sign too.</p>
            @endif
        </section>

        @if ($canSign || $canReject)
            <section class="part">
                <h2>Your decision</h2>
                <div class="forms">
                    @if ($canSign)
                        <form method="post" action="{{ route('countersign.approve', $approval->id) }}">
                            @csrf
                            <label for="note">Note (optional)</label>
                            <textarea id="note" name="note" maxlength="2000">{{ old('note') }}</textarea>
                            <button class="primary">Sign and approve</button>
                        </form>
                    @endif
                    @if ($canReject)
                        <form method="post" action="{{ route('countersign.reject', $approval->id) }}">
                            @csrf
                            <label for="reason">Reason for rejecting</label>
                            <textarea id="reason" name="reason" maxlength="2000" required @error('reason') aria-invalid="true" aria-describedby="reason-error" @enderror>{{ old('reason') }}</textarea>
                            @error('reason') <p class="error small" id="reason-error">{{ $message }}</p> @enderror
                            <button class="danger">Reject</button>
                        </form>
                    @endif
                </div>
            </section>
        @endif

        @if ($canWithdraw)
            <section class="part">
                <form method="post" action="{{ route('countersign.withdraw', $approval->id) }}">
                    @csrf
                    <p class="muted">You requested this, so someone else has to approve it.</p>
                    <button class="plain">Withdraw request</button>
                </form>
            </section>
        @endif

        <section class="part">
            <h2>Record</h2>
            <ol class="log small">
                @foreach ($approval->entries as $entry)
                    @php($recorded = \Carbon\CarbonImmutable::parse($entry->recorded_at)->setTimezone(config('app.timezone')))
                    @php($remark = $entry->details()['note'] ?? $entry->details()['reason'] ?? null)
                    <li>
                        <time datetime="{{ $recorded->toIso8601String() }}">{{ $recorded->format('j M Y, H:i:s') }}</time>
                        <span>
                            {{ $entry->type->label() }}@if ($entry->actor()) by {{ VisibleText::of(Countersign::describe($entry->actor())) }}@endif
                            @if (is_string($remark)) <q>{{ VisibleText::of($remark) }}</q> @endif
                        </span>
                    </li>
                @endforeach
            </ol>
            <p class="muted small" style="margin-top: 1rem">Reference {{ $approval->id }}</p>
        </section>
    </article>
@endsection

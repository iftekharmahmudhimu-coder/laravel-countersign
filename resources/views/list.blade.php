@use('Countersign\Facades\Countersign')
@use('Countersign\Support\VisibleText')

<ul class="sheet list">
    @foreach ($requests as $item)
        <li>
            <a href="{{ route('countersign.show', $item->id) }}">
                <span class="title">{{ VisibleText::of($item->summary ?? 'Run the "'.$item->tool.'" tool') }}</span>
                <span class="side small">
                    @if ($showStatus)
                        <span class="status status-{{ $item->status->value }}">{{ $item->status->label() }}</span>
                    @elseif ($item->expires_at)
                        Expires {{ $item->expires_at->diffForHumans() }}
                    @endif
                </span>
                <span class="muted small">
                    @if ($item->requester()) Requested by {{ VisibleText::of(Countersign::describe($item->requester())) }}, @endif
                    {{ $item->created_at->diffForHumans() }}
                </span>
                @unless ($showStatus)
                    <span class="side muted small">{{ $item->signatures($item->stage)->count() }} of {{ $item->currentStage()->count }} signed</span>
                @endunless
            </a>
        </li>
    @endforeach
</ul>

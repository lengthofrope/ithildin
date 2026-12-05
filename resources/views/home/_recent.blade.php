<div class="recent__list">
    <table class="recent__table">
        <thead>
            <tr>
                <th scope="col">{{ __('Note') }}</th>
                <th scope="col">{{ __('By') }}</th>
                <th scope="col">{{ __('Date') }}</th>
                <th scope="col">{{ __('Status') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($notes as $note)
                @php($status = $statuses[$note->id])
                <tr>
                    <td class="recent__text">
                        <a class="recent__link" href="{{ route('notes.show', $note->id) }}">
                            @if ($note->visibility === \App\Notes\NoteVisibility::Private)
                                <svg class="notes__lock" data-private-note viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" role="img" aria-label="{{ __('Private') }}"><rect width="18" height="11" x="3" y="11" rx="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
                            @endif
                            {{ \Illuminate\Support\Str::limit($note->text, 140) }}
                        </a>
                    </td>
                    <td class="recent__by">{{ $note->author->username }}</td>
                    <td class="recent__date"><time datetime="{{ $note->created_at->toIso8601String() }}">{{ $note->created_at->format('j M Y') }}</time></td>
                    <td class="recent__status"><span class="badge badge--{{ $status['key'] }}" data-note-status="{{ $status['key'] }}">{{ $status['label'] }}</span></td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

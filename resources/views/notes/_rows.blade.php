<div class="notes">
    <table class="notes__table">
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
                @php($inOtherRealm = ($switchRealm ?? false) && $note->realm_id !== ($activeRealmId ?? null))
                <tr>
                    <td class="notes__text">
                        @if ($inOtherRealm)
                            <form method="POST" action="{{ route('realm.switch') }}">
                                @csrf
                                <input type="hidden" name="realm_id" value="{{ $note->realm_id }}">
                                <input type="hidden" name="note_id" value="{{ $note->id }}">
                                <button class="notes__link" type="submit">
                                    @if ($note->visibility === \App\Notes\NoteVisibility::Private)
                                        <svg class="notes__lock" data-private-note viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" role="img" aria-label="{{ __('Private') }}"><rect width="18" height="11" x="3" y="11" rx="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
                                    @endif
                                    {{ \Illuminate\Support\Str::limit($note->text, 140) }}
                                </button>
                            </form>
                        @else
                            <a class="notes__link" href="{{ route('notes.show', $note->id) }}">
                                @if ($note->visibility === \App\Notes\NoteVisibility::Private)
                                    <svg class="notes__lock" data-private-note viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" role="img" aria-label="{{ __('Private') }}"><rect width="18" height="11" x="3" y="11" rx="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
                                @endif
                                {{ \Illuminate\Support\Str::limit($note->text, 140) }}
                            </a>
                        @endif
                    </td>
                    <td>{{ $note->author->username }}</td>
                    <td><time datetime="{{ $note->created_at->toIso8601String() }}">{{ $note->created_at->format('j M Y') }}</time></td>
                    <td><span class="notes__status notes__status--{{ $note->embeddingStatus()->value }}" data-embedding-status="{{ $note->embeddingStatus()->value }}">{{ $note->embeddingStatus()->label() }}</span></td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

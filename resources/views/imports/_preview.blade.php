<section class="imports__preview" aria-labelledby="import-preview-title">
    <h2 class="capture__title" id="import-preview-title">{{ __('First rows') }}</h2>
    <div class="imports__table-wrap">
        <table class="imports__table">
            <thead>
                <tr>@foreach ($headers as $header)<th scope="col">{{ $header }}</th>@endforeach</tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr>@foreach ($headers as $header)<td>{{ $row[$header] ?? '' }}</td>@endforeach</tr>
                @endforeach
            </tbody>
        </table>
    </div>
</section>

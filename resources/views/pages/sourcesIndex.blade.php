@extends('layouts.app')

@section('title', 'Sources')

@section('content')
    <div class="lawse-container">
        <div class="section__head">
            <h1 class="lawse-h1">Legal sources</h1>
            <p class="lawse-lead">
                Documents held in the Lawse corpus. Each source is tagged with a jurisdiction
                and a verification status.
            </p>
        </div>

        <form method="get" action="{{ route('sources.index') }}" class="source-filter">
            <div class="field source-filter__field">
                <label for="filter-jurisdiction">Jurisdiction</label>
                <select id="filter-jurisdiction" name="jurisdiction" onchange="this.form.submit()">
                    <option value="">All jurisdictions</option>
                    @foreach ($jurisdictions as $jurisdiction)
                        <option value="{{ $jurisdiction }}" @selected($jurisdiction === $jurisdiction)>
                            {{ str_replace('_', ' ', $jurisdiction) }}
                        </option>
                    @endforeach
                </select>
            </div>
        </form>

        @if ($documents->count() === 0)
            <div class="alert alert--error">No sources are available yet. Documents must first be
                uploaded through the admin area.</div>
        @endif

        @if ($documents->count() > 0)
            <div class="doc-list">
                @foreach ($documents as $document)
                    <a href="{{ route('sources.show', $document) }}" class="doc-list__item">
                        <span class="doc-list__title">{{ $document->title }}</span>

                        <span class="doc-list__side">
                            <span class="badge badge--{{ $document->verification_status }}">
                                {{ $document->verification_status }}
                            </span>
                        </span>

                        <span class="doc-list__meta">
                            {{ str_replace('_', ' ', $document->document_type) }}
                            · {{ str_replace('_', ' ', $document->jurisdiction) }}
                            @if ($document->chunks_count)
                                · {{ $document->chunks_count }} provision{{ $document->chunks_count === 1 ? '' : 's' }}
                            @endif
                            @if ($document->issuing_authority)
                                · {{ $document->issuing_authority }}
                            @endif
                        </span>
                    </a>
                @endforeach
            </div>

            {{ $documents->links() }}
        @endif
    </div>
@endsection

@extends('layouts.app')

@section('title', 'Provision — ' . $document->title)

@section('content')
    <div class="lawse-container">
        <div class="section__head">
            <a class="back-link" href="{{ route('sources.show', $document) }}">&larr; Back to {{ $document->title }}</a>

            <h1 class="lawse-h1 provision-page-title">
                @if ($chunk->section_number)
                    § {{ $chunk->section_number }}
                @endif
                {{ $chunk->heading ?: 'Provision' }}
            </h1>
            <p class="lawse-lead">
                From <strong>{{ $document->title }}</strong> ·
                {{ str_replace('_', ' ', $document->jurisdiction) }}
            </p>
        </div>

        <div class="provision-card provision-card--full">
            <div class="provision-card__body">{{ $chunk->content }}</div>
        </div>

        @if ($siblingChunks->isNotEmpty())
            <div class="section__head">
                <h2 class="lawse-h2">Other provisions in this document</h2>
            </div>

            <div class="doc-list">
                @foreach ($siblingChunks as $sibling)
                    <details class="provision-card">
                        <summary class="provision-card__summary">
                            @if ($sibling->section_number)
                                <span class="provision-card__section">§ {{ $sibling->section_number }}</span>
                            @endif
                            <span class="provision-card__heading">
                                {{ $sibling->heading ?: 'Provision #' . ($sibling->chunk_index + 1) }}
                            </span>
                        </summary>
                        <div class="provision-card__body">{{ $sibling->content }}</div>
                    </details>
                @endforeach
            </div>
        @endif
    </div>
@endsection

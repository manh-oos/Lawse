@extends('layouts.app')

@section('title', $document->title)

@section('content')
    <div class="lawse-container">
        <div class="source-header">
            <div class="source-header__top">
                <h1 class="lawse-h1">{{ $document->title }}</h1>
                <span class="badge badge--{{ $document->verification_status }}">
                    {{ $document->verification_status }}
                </span>
            </div>

            <dl class="source-meta">
                <div class="source-meta__row">
                    <dt>Type</dt>
                    <dd>{{ str_replace('_', ' ', $document->document_type) }}</dd>
                </div>
                <div class="source-meta__row">
                    <dt>Jurisdiction</dt>
                    <dd>{{ str_replace('_', ' ', $document->jurisdiction) }}</dd>
                </div>
                @if ($document->issuing_authority)
                    <div class="source-meta__row">
                        <dt>Issuing authority</dt>
                        <dd>{{ $document->issuing_authority }}</dd>
                    </div>
                @endif
                @if ($document->version_date)
                    <div class="source-meta__row">
                        <dt>Version date</dt>
                        <dd>{{ $document->version_date->format('d M Y') }}</dd>
                    </div>
                @endif
                @if ($document->source_url)
                    <div class="source-meta__row">
                        <dt>Source</dt>
                        <dd><a href="{{ $document->source_url }}" rel="noopener">{{ $document->source_url }}</a></dd>
                    </div>
                @endif
            </dl>
        </div>

        <div class="section__head">
            <h2 class="lawse-h2">Provisions ({{ count($chunks) }})</h2>
            <p class="lawse-lead">
                Extracted sections of this document. These are the passages the assistant can cite.
            </p>
        </div>

        @if ($chunks->isEmpty())
            <div class="alert alert--error">
                No provisions have been extracted from this document yet.
            </div>
        @endif

        @if ($chunks->isNotEmpty())
            <div class="doc-list">
                @foreach ($chunks as $chunk)
                    <details class="provision-card">
                        <summary class="provision-card__summary">
                            @if ($chunk->section_number)
                                <span class="provision-card__section">§ {{ $chunk->section_number }}</span>
                            @endif
                            <span class="provision-card__heading">
                                {{ $chunk->heading ?: 'Provision #' . ($chunk->chunk_index + 1) }}
                            </span>
                        </summary>
                        <div class="provision-card__body">{{ $chunk->content }}</div>
                    </details>
                @endforeach
            </div>
        @endif

        <p class="back-link">
            <a href="{{ route('sources.index') }}">&larr; All sources</a>
        </p>
    </div>
@endsection

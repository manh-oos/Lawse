@extends('layouts.app')

@section('title', 'Evidence before answers')

@section('content')
    <section class="hero">
        <div class="lawse-container">
            <h1 class="lawse-h1">Legal help, backed by the text of the law.</h1>
            <p class="lawse-lead">
                Lawse answers questions about Pakistani law by showing the exact provisions
                it relies on. Every response carries its evidence — if none is found, it says so.
            </p>
            <div class="hero__actions">
                <a href="{{ route('chat.show') }}" class="btn btn--accent">Ask the assistant</a>
                <a href="{{ route('sources.index') }}" class="btn btn--light">Browse the sources</a>
            </div>
        </div>
    </section>

    <section class="section">
        <div class="lawse-container">
            <div class="section__head">
                <h2 class="lawse-h2">How Lawse works</h2>
                <p class="lawse-lead">Three rules, in this order.</p>
            </div>

            <div class="feature-grid">
                <div class="feature">
                    <h3>Evidence before answers</h3>
                    <p>
                        Each response lists the provisions it relied on, with a relevance score
                        and a link to the source document. No source, no answer.
                    </p>
                </div>
                <div class="feature feature--accent">
                    <h3>Bilingual by design</h3>
                    <p>
                        Ask in English or Urdu. Choose Urdu and the whole interface switches
                        to a right-to-left layout.
                    </p>
                </div>
                <div class="feature">
                    <h3>Every jurisdiction</h3>
                    <p>
                        Federal, Punjab, Sindh, Khyber Pakhtunkhwa, Balochistan, Islamabad
                        Capital Territory, Azad Jammu &amp; Kashmir, and Gilgit-Baltistan.
                    </p>
                </div>
            </div>
        </div>
    </section>

    <section class="section section--dark">
        <div class="lawse-container">
            <div class="section__head">
                <h2 class="lawse-h2">Jurisdictions supported</h2>
                <p class="lawse-lead">Documents are tagged by jurisdiction so evidence stays in scope.</p>
            </div>
            <div class="jurisdiction-list">
                @foreach (\App\Models\LegalDocument::JURISDICTIONS as $jurisdiction)
                    <span class="badge badge--neutral">{{ str_replace('_', ' ', $jurisdiction) }}</span>
                @endforeach
            </div>
        </div>
    </section>
@endsection

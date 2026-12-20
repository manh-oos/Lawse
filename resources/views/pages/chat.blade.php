@extends('layouts.app', ['dir' => (($conversation?->language ?? 'en') === 'ur') ? 'rtl' : 'ltr'])

@section('title', 'Ask the assistant')

@section('content')
    @php
        $statusMeta = [
            'no_evidence'    => ['label' => 'No evidence found', 'class' => 'badge--unverified'],
            'evidence_found' => ['label' => 'Evidence found', 'class' => 'badge--verified'],
            'unverified'     => ['label' => 'Source unverified', 'class' => 'badge--outdated'],
        ];
        $isUrdu = ($conversation?->language ?? 'en') === 'ur';
        $loadingText = $isUrdu
            ? 'Lawse قانونی دستاویزات میں تلاش کر رہا ہے…'
            : 'Lawse is searching the law corpus…';

        // Starter prompts for the empty state — plain question seeds, no
        // legal claims of their own. One set per language.
        $starterPrompts = $isUrdu
            ? [
                'آئین پاکستان آزادیِ تقریر کے بارے میں کیا کہتا ہے؟',
                'کنٹریکٹ ایکٹ 1872 کے تحت ایک معتبر معاہدے کی شرائط کیا ہیں؟',
                'قانونِ مجرمانہ کے تحت ملازمین کے بنیادی حقوق کیا ہیں؟',
                'معاہدے کی خلاف ورزی پر کون سے قانونی راستے دستیاب ہیں؟',
            ]
            : [
                'What does the Constitution of Pakistan say about freedom of speech?',
                'What are the conditions for a valid contract under the Contract Act, 1872?',
                'What are the basic employee rights under the Pakistan Penal Code and labour ordinances?',
                'What remedies are available for breach of contract under Pakistani law?',
            ];
    @endphp

    <div class="lawse-container lawse-container--chat">
        @if (($result = session('chat_result')) !== null)
            @if ($result['status'] === 'no_evidence')
                <div class="alert alert--error" role="alert">
                    {{ $isUrdu
                        ? 'اس سوال کے لیے ابھی کوئی متعلقہ قانونی شق نہیں ملی۔ متعلقہ قوانین میں سے تلاش کریں یا سوال دوبارہ لکھیں۔ یہ تحقیقی معاونت ہے، قانونی مشورہ نہیں۔'
                        : 'No relevant provisions were found in the law corpus for this question yet. Try rephrasing or a related provision — treat any answer as research support, not legal advice.' }}
                </div>
            @else
                <div class="alert alert--success" role="status">
                    {{ $isUrdu
                        ? count($result['citations']) . ' متعلقہ شقیں شواہد کے طور پر درج کی گئیں۔'
                        : count($result['citations']) . ' provision' . (count($result['citations']) === 1 ? '' : 's') . ' cited as evidence for your question.' }}
                </div>
            @endif
        @endif

        <div class="chat-shell">
            {{-- ----------------------------------------------------------
                 Sidebar: conversation history scoped to this browser.
                 ---------------------------------------------------------- --}}
            <aside class="chat-sidebar">
                <div class="chat-sidebar__top">
                    <button
                        type="button"
                        class="chat-sidebar__toggle"
                        id="chat-sidebar-toggle"
                        aria-expanded="true"
                        aria-controls="chat-sidebar-panel"
                    >
                        <span aria-hidden="true">☰</span>
                        {{ $isUrdu ? 'چٹس' : 'Chats' }}
                    </button>

                    <form method="post" action="{{ route('chat.new') }}" class="chat-new">
                        @csrf
                        <button type="submit" class="btn btn--accent chat-new__button">
                            {{ $isUrdu ? '＋ نیا چیٹ' : '＋ New chat' }}
                        </button>
                    </form>
                </div>

                <nav id="chat-sidebar-panel" class="chat-sidebar__panel" aria-label="{{ $isUrdu ? 'گزشتہ بات چیت' : 'Conversation history' }}">
                    @forelse ($history as $item)
                        <div class="chat-history__item {{ $conversation?->id === $item->id ? 'is-active' : '' }}">
                            <a
                                href="{{ route('chat.switch', $item) }}"
                                class="chat-history__link"
                                title="{{ $item->title }}"
                            >
                                {{ $item->title ?: ($isUrdu ? 'نیا چیٹ' : 'New chat') }}
                            </a>
                            <form method="post" action="{{ route('chat.destroy', $item) }}" class="chat-history__delete"
                                  onsubmit="return confirm('{{ $isUrdu ? 'کیا آپ واقعی اس چیٹ کو حذف کرنا چاہتے ہیں؟' : 'Delete this chat?' }}');">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="chat-history__delete-button"
                                        aria-label="{{ $isUrdu ? 'چٹ حذف کریں' : 'Delete chat' }}">×</button>
                            </form>
                        </div>
                    @empty
                        <p class="chat-history__empty">
                            {{ $isUrdu ? 'ابھی کوئی چیٹ موجود نہیں۔' : 'No chats yet.' }}
                        </p>
                    @endforelse
                </nav>
            </aside>

            {{-- ----------------------------------------------------------
                 Main viewport: thread, welcome state, composer.
                 ---------------------------------------------------------- --}}
            <div class="chat-main">
                <div class="chat-thread" id="chat-thread">
                    @if ($messages->isEmpty())
                        <div class="chat-welcome">
                            <h1 class="chat-welcome__title">
                                {{ $isUrdu ? 'پاکستانی قانون کے بارے میں پوچھیں' : 'Ask about Pakistani law' }}
                            </h1>
                            <p class="chat-welcome__sub">
                                {{ $isUrdu
                                    ? 'Lawse پہلے قانونی دستاویزات سے شواہد دکھاتا ہے، پھر جواب دیتا ہے۔'
                                    : 'Lawse shows the provisions it finds before it answers. No login needed — your chat history stays on this device.' }}
                            </p>
                            <div class="chat-prompts">
                                @foreach ($starterPrompts as $prompt)
                                    <button type="button" class="chip js-prompt" data-question="{{ $prompt }}">
                                        {{ $prompt }}
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    @foreach ($messages as $message)
                        <article class="chat-message chat-message--{{ $message->role }}">
                            <div class="chat-message__role">
                                {{ $message->role === 'user' ? ($isUrdu ? 'آپ' : 'You') : 'Lawse' }}
                            </div>

                            @if ($message->role === 'assistant' && $message->citations->isNotEmpty())
                                {{-- Answer plus real stored citations only. --}}
                                <div class="chat-message__body">{{ $message->content }}</div>

                                <div class="chat-evidence">
                                    <p class="chat-evidence__title">
                                        {{ $isUrdu ? 'درج شدہ قانونی شقیں' : 'Cited provisions' }}
                                    </p>

                                    @foreach ($message->citations as $citation)
                                        <div class="evidence-card">
                                            <div class="evidence-card__head">
                                                <div class="evidence-card__title">
                                                    @if ($citation->chunk?->document)
                                                        <a href="{{ route('sources.show', $citation->chunk->document) }}">
                                                            {{ $citation->chunk->document->title }}
                                                        </a>
                                                    @else
                                                        {{ $isUrdu ? 'درج شدہ شق' : 'Cited provision' }}
                                                    @endif
                                                    @if ($citation->chunk?->section_number)
                                                        &nbsp;· § {{ $citation->chunk->section_number }}
                                                    @endif
                                                </div>
                                                <div class="evidence-card__score">
                                                    {{ $isUrdu ? 'مطابقت' : 'match' }} {{ round($citation->relevance_score * 100) }}%
                                                </div>
                                            </div>

                                            @if ($citation->chunk?->heading)
                                                <div class="evidence-card__meta">{{ $citation->chunk->heading }}</div>
                                            @endif

                                            @if ($citation->chunk?->content)
                                                <details class="evidence-card__detail">
                                                    <summary>{{ $isUrdu ? 'قانون کا متن' : 'Provision text' }}</summary>
                                                    <div class="evidence-card__provision">{{ $citation->chunk->content }}</div>
                                                </details>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                            @else
                                <div class="chat-message__body">{{ $message->content }}</div>
                            @endif

                            @if ($message->role === 'assistant' && is_array($message->follow_ups ?? null) && $message->follow_ups !== [])
                                <div class="chat-followups">
                                    <p class="chat-followups__title">
                                        {{ $isUrdu ? 'مزید سوالات' : 'Follow-up questions' }}
                                    </p>
                                    <div class="chat-followups__list">
                                        @foreach ($message->follow_ups as $followUp)
                                            <button type="button" class="chip js-followup" data-question="{{ $followUp }}">
                                                {{ $followUp }}
                                            </button>
                                        @endforeach
                                    </div>
                                </div>
                            @endif

                            @if ($message->role === 'assistant' && ($meta = $statusMeta[$message->answer_status] ?? null))
                                <div class="chat-message__status">
                                    <span class="badge {{ $meta['class'] }}">
                                        {{ $isUrdu ? ['no_evidence' => 'کوئی شواہد نہیں ملے', 'evidence_found' => 'شواہد ملے', 'unverified' => 'ماخذ غیر تصدیق شدہ'][$message->answer_status] ?? $meta['label'] : $meta['label'] }}
                                    </span>
                                </div>
                            @endif
                        </article>
                    @endforeach

                    <div class="chat-loading" id="chat-loading" hidden>
                        <span class="chat-loading__dot" aria-hidden="true"></span>
                        {{ $loadingText }}
                    </div>
                </div>

                <form method="post" action="{{ route('chat.store') }}" class="chat-composer" id="chat-composer">
                    @csrf

                    <div class="chat-composer__options">
                        <div class="chat-composer__select">
                            <select name="jurisdiction" aria-label="{{ $isUrdu ? 'حکومتی علاقہ' : 'Jurisdiction' }}">
                                <option value="">{{ $isUrdu ? 'تمام علاقے' : 'All jurisdictions' }}</option>
                                @foreach (config('lawse.jurisdictions') as $jurisdiction)
                                    <option value="{{ $jurisdiction }}" @selected(($conversation?->jurisdiction ?? '') === $jurisdiction)>
                                        {{ str_replace('_', ' ', $jurisdiction) }}
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div class="chat-composer__select">
                            <select name="language" aria-label="{{ $isUrdu ? 'زبان' : 'Language' }}">
                                <option value="en" @selected(($conversation?->language ?? 'en') === 'en')>English</option>
                                <option value="ur" @selected(($conversation?->language ?? 'en') === 'ur')>اردو (Urdu)</option>
                            </select>
                        </div>
                    </div>

                    <div class="chat-composer__row">
                        <textarea
                            id="chat-question"
                            name="question"
                            rows="2"
                            placeholder="{{ $isUrdu ? 'پاکستانی قانون کے بارے میں سوال کریں…' : 'Ask a question about Pakistani law…' }}"
                            aria-label="{{ $isUrdu ? 'سوال' : 'Question' }}"
                            required
                            minlength="5"
                        ></textarea>
                        <button type="submit" class="btn btn--primary" id="chat-submit">
                            {{ $isUrdu ? 'بھیجیں' : 'Send' }}
                        </button>
                    </div>

                    <p class="chat-composer__hint">
                        {{ $isUrdu
                            ? 'Lawse پہلے وہ شواہد دکھاتا ہے جو اسے ملے۔ یہ تحقیقی معاونت ہے، قانونی مشورہ نہیں۔'
                            : 'Lawse shows the evidence it finds first. This is research support, not legal advice.' }}
                    </p>
                </form>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        (function () {
            var input = document.getElementById('chat-question');
            var submit = document.getElementById('chat-submit');
            var thread = document.getElementById('chat-thread');
            var loading = document.getElementById('chat-loading');
            var composer = document.getElementById('chat-composer');

            function focusComposer() {
                if (!input) return;
                input.focus();
                if (thread) thread.scrollTop = thread.scrollHeight;
            }

            // Auto-expanding textarea composer.
            if (input) {
                var resize = function () {
                    input.style.height = 'auto';
                    input.style.height = Math.min(input.scrollHeight, 160) + 'px';
                };
                input.addEventListener('input', resize);
                resize();
            }

            // Loading state while a question is being answered.
            if (composer) {
                composer.addEventListener('submit', function () {
                    if (submit) {
                        submit.disabled = true;
                        submit.textContent = '…';
                    }
                    if (loading) loading.hidden = false;
                    if (thread) thread.scrollTop = thread.scrollHeight;
                });
            }

            // Follow-up chips: tap to prefill the composer (not auto-send).
            Array.prototype.forEach.call(
                document.querySelectorAll('.js-followup, .js-prompt'),
                function (chip) {
                    chip.addEventListener('click', function () {
                        var question = chip.getAttribute('data-question') || '';
                        if (input) {
                            input.value = question;
                            focusComposer();
                            if (input) input.style.height = Math.min(input.scrollHeight, 160) + 'px';
                        }
                    });
                }
            );

            // Collapsible sidebar on narrow screens.
            var sidebarToggle = document.getElementById('chat-sidebar-toggle');
            var sidebarPanel = document.getElementById('chat-sidebar-panel');
            if (sidebarToggle && sidebarPanel) {
                sidebarToggle.addEventListener('click', function () {
                    var hidden = sidebarPanel.hasAttribute('hidden');
                    if (hidden) sidebarPanel.removeAttribute('hidden');
                    else sidebarPanel.setAttribute('hidden', '');
                    sidebarToggle.setAttribute('aria-expanded', hidden ? 'true' : 'false');
                });
            }
        })();
    </script>
@endpush

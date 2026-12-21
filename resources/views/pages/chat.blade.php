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
                <div class="alert alert--error chat-result" role="alert">
                    <p class="chat-result__lead">
                        {{ $isUrdu
                            ? 'اس سوال کے لیے قانونی دستاویزات سے معاونِ شق نہیں ملی۔'
                            : 'No supporting provisions were found in the law corpus for this question yet.' }}
                    </p>
                    <div class="chat-result__actions">
                        <button type="button" class="chip js-rephrase">
                            {{ $isUrdu ? 'سوال دوبارہ لکھیں' : 'Rephrase your question' }}
                        </button>
                        <a class="chip" href="{{ route('sources.index') }}">
                            {{ $isUrdu ? 'قانونی مصادر دیکھیں' : 'Browse legal sources' }}
                        </a>
                        <a class="chip" href="{{ route('chat.new') }}">
                            {{ $isUrdu ? 'نیا چیٹ شروع کریں' : 'Start a new chat' }}
                        </a>
                    </div>
                </div>
            @else
                <div class="alert alert--success chat-result" role="status">
                    <p class="chat-result__lead">
                        {{ $isUrdu
                            ? count($result['citations']) . ' متعلقہ شقیں شواہد کے طور پر درج کی گئیں۔'
                            : count($result['citations']) . ' provision' . (count($result['citations']) === 1 ? '' : 's') . ' cited as evidence for your question.' }}
                    </p>
                    <div class="chat-result__actions">
                        <a class="chip" href="{{ route('sources.index') }}">
                            {{ $isUrdu ? 'تمام قانونی مصادر دیکھیں' : 'View all legal sources' }}
                        </a>
                    </div>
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
                            <span class="chat-welcome__mark" aria-hidden="true"></span>
                            <h1 class="chat-welcome__title">
                                {{ $isUrdu ? 'پاکستانی قانون کے بارے میں پوچھیں' : 'Ask about Pakistani law' }}
                            </h1>
                            <p class="chat-welcome__sub">
                                {{ $isUrdu
                                    ? 'Lawse پہلے قانونی دستاویزات سے شواہد دکھاتا ہے، پھر جواب دیتا ہے۔'
                                    : 'Lawse shows the provisions it finds before it answers. No login needed — your chat history stays on this device.' }}
                            </p>
                            <p class="chat-welcome__label">
                                {{ $isUrdu ? 'ان میں سے ایک سوال آزمائیں' : 'Try one of these' }}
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
                        @php($status = $message->role === 'assistant' ? ($statusMeta[$message->answer_status] ?? null) : null)
                        <article class="chat-message chat-message--{{ $message->role }}">
                            <div class="chat-message__head">
                                <span
                                    class="chat-message__avatar {{ $message->role === 'user' ? 'chat-message__avatar--user' : 'chat-message__avatar--assistant' }}"
                                    aria-hidden="true"
                                >{{ $message->role === 'user' ? 'A' : '§' }}</span>
                                <span class="chat-message__role">
                                    {{ $message->role === 'user' ? ($isUrdu ? 'آپ' : 'You') : 'Lawse' }}
                                </span>
                                @if ($status)
                                    <span class="badge {{ $status['class'] }}">
                                        {{ $isUrdu ? ['no_evidence' => 'کوئی شواہد نہیں ملے', 'evidence_found' => 'شواہد ملے', 'unverified' => 'ماخذ غیر تصدیق شدہ'][$message->answer_status] ?? $status['label'] : $status['label'] }}
                                    </span>
                                @endif
                                <time class="chat-message__time" datetime="{{ $message->created_at->toIso8601String() }}">
                                    {{ $message->created_at->format('g:i a') }}
                                </time>
                            </div>

                            @if ($message->role === 'assistant' && $message->citations->isNotEmpty())
                                {{-- Answer plus real stored citations only. --}}
                                <div class="chat-message__body" id="message-{{ $message->id }}">{{ $message->content }}</div>

                                <div class="chat-evidence">
                                    <p class="chat-evidence__title">
                                        {{ $isUrdu ? 'درج شدہ قانونی شقیں' : 'Cited provisions' }}
                                        <span class="chat-evidence__count">
                                            {{ $isUrdu ? $message->citations->count() . ' شق' : $message->citations->count() . ' provision' . ($message->citations->count() === 1 ? '' : 's') }}
                                        </span>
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
                                                <div class="evidence-card__score" title="{{ $isUrdu ? 'مطابقت' : 'Match' }} {{ round($citation->relevance_score * 100) }}%">
                                                    <span class="evidence-card__meter" aria-hidden="true">
                                                        <span style="width: {{ round($citation->relevance_score * 100) }}%"></span>
                                                    </span>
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

                            @if ($message->role === 'assistant')
                                <div class="chat-message__tools">
                                    <button type="button" class="js-copy" data-target="message-{{ $message->id }}"
                                            aria-label="{{ $isUrdu ? 'جواب کاپی کریں' : 'Copy answer' }}">
                                        {{ $isUrdu ? 'کاپی کریں' : 'Copy' }}
                                    </button>
                                </div>
                            @endif
                        </article>
                    @endforeach

                    <div class="chat-loading" id="chat-loading" hidden>
                        <span class="chat-loading__spinner" aria-hidden="true"></span>
                        <span class="chat-loading__text">{{ $loadingText }}</span>
                        <span class="chat-loading__step" aria-hidden="true"></span>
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
                            maxlength="4000"
                        ></textarea>
                        <button type="submit" class="btn btn--primary" id="chat-submit">
                            {{ $isUrdu ? 'بھیجیں' : 'Send' }}
                        </button>
                    </div>

                    <div class="chat-composer__footer">
                        <span class="chat-composer__hint" id="chat-counter" aria-live="polite">
                            {{ $isUrdu ? 'تفصیلی سوال بہتر نتائج دیتے ہیں۔ یہ تحقیقی معاونت ہے، قانونی مشورہ نہیں۔' : 'More detail yields better results. Research support, not legal advice.' }}
                        </span>
                        <span class="chat-composer__count" id="chat-count">0 / 4000</span>
                    </div>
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
            var counter = document.getElementById('chat-counter');
            var count = document.getElementById('chat-count');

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

            // Live character counter next to the composer hint.
            var counterDefault = counter ? counter.textContent : '';
            if (input && count) {
                var updateCount = function () {
                    var len = input.value.length;
                    count.textContent = len + ' / 4000';
                    count.classList.toggle('chat-composer__count--over', len > 3500);
                };
                input.addEventListener('input', updateCount);
                updateCount();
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

            // Follow-up / starter chips: tap to prefill the composer (not auto-send).
            Array.prototype.forEach.call(
                document.querySelectorAll('.js-followup, .js-prompt'),
                function (chip) {
                    chip.addEventListener('click', function () {
                        var question = chip.getAttribute('data-question') || '';
                        if (input) {
                            input.value = question;
                            if (counter && counterDefault) counter.textContent = counterDefault;
                            input.dispatchEvent(new Event('input'));
                            focusComposer();
                        }
                    });
                }
            );

            // "Rephrase" action on the no-evidence alert: focus the composer
            // and select whatever question text is already there.
            Array.prototype.forEach.call(
                document.querySelectorAll('.js-rephrase'),
                function (btn) {
                    btn.addEventListener('click', function () {
                        if (!input) return;
                        input.focus();
                        input.select();
                        focusComposer();
                    });
                }
            );

            // Copy-to-clipboard for assistant answers.
            Array.prototype.forEach.call(
                document.querySelectorAll('.js-copy'),
                function (btn) {
                    btn.addEventListener('click', function () {
                        var target = document.getElementById(btn.getAttribute('data-target'));
                        if (!target || !navigator.clipboard) return;
                        navigator.clipboard.writeText(target.innerText).then(function () {
                            var original = btn.textContent;
                            btn.textContent = '✓ Copied';
                            setTimeout(function () { btn.textContent = original; }, 1600);
                        }).catch(function () {});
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

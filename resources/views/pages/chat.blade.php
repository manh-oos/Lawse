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

        $thinkingText = $isUrdu ? 'Lawse جواب دے رہا ہے…' : 'Lawse is answering…';
        $thinkingSlowText = $isUrdu ? 'تھوڑا وقت لگ رہا ہے…' : 'This can take a few seconds…';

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

        $conversationTitle = $conversation?->title ?: ($isUrdu ? 'نیا چیٹ' : 'New chat');
    @endphp

    <div class="lawse-container lawse-container--chat">
    <div class="chat-app"
         data-thinking="{{ $thinkingText }}"
         data-thinking-slow="{{ $thinkingSlowText }}">
        {{-- ============================ Sidebar ============================ --}}
        <aside class="chat-sidebar" aria-label="{{ $isUrdu ? 'چٹس' : 'Chats' }}">
            <div class="chat-sidebar__brand">
                <span class="chat-sidebar__mark" aria-hidden="true"></span>
                Lawse
            </div>

            <form method="post" action="{{ route('chat.new') }}" class="chat-sidebar__new">
                @csrf
                <button type="submit" class="chat-new__button">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                        <path d="M12 5v14M5 12h14"/>
                    </svg>
                    {{ $isUrdu ? 'نیا چیٹ' : 'New chat' }}
                </button>
            </form>

            <nav class="chat-history">
                @forelse ($history as $item)
                    <div class="chat-history__item {{ $conversation?->id === $item->id ? 'is-active' : '' }}">
                        <a href="{{ route('chat.switch', $item) }}" class="chat-history__link" title="{{ $item->title }}">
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

            <div class="chat-sidebar__foot">
                <a class="chat-sidebar__link" href="{{ route('sources.index') }}">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20M4 19.5A2.5 2.5 0 0 0 6.5 22H20V2H6.5A2.5 2.5 0 0 0 4 4.5v15z"/>
                    </svg>
                    {{ $isUrdu ? 'قانونی مصادر' : 'Legal sources' }}
                </a>
                <p class="chat-sidebar__note">
                    {{ $isUrdu ? 'یہ تحقیقی معاونت ہے، قانونی مشورہ نہیں۔' : 'For research support, not legal advice.' }}
                </p>
            </div>
        </aside>

        {{-- ============================ Main ============================= --}}
        <main class="chat-main">
            <header class="chat-topbar">
                <span class="chat-topbar__title">{{ $conversationTitle }}</span>
                <span class="chat-topbar__hint">
                    {{ $isUrdu ? '⌘ / سے سوال لکھیں' : 'Press / to type a question' }}
                </span>
            </header>

            @if (($result = session('chat_result')) !== null)
                <div class="chat-flash" role="{{ $result['status'] === 'no_evidence' ? 'alert' : 'status' }}">
                    @if ($result['status'] === 'no_evidence')
                        <div class="chat-flash__row">
                            <span class="chat-flash__dot chat-flash__dot--warn" aria-hidden="true"></span>
                            <span class="chat-flash__lead">
                                {{ $isUrdu
                                    ? 'اس سوال کے لیے قانونی دستاویزات سے معاونِ شق نہیں ملی۔'
                                    : 'No supporting provisions were found in the law corpus yet.' }}
                            </span>
                        </div>
                        <div class="chat-flash__actions">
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
                    @else
                        <div class="chat-flash__row">
                            <span class="chat-flash__dot" aria-hidden="true"></span>
                            <span class="chat-flash__lead">
                                {{ $isUrdu
                                    ? count($result['citations']) . ' متعلقہ شقیں شواہد کے طور پر درج کی گئیں۔'
                                    : count($result['citations']) . ' provision' . (count($result['citations']) === 1 ? '' : 's') . ' cited as evidence for your question.' }}
                            </span>
                        </div>
                        <div class="chat-flash__actions">
                            <a class="chip" href="{{ route('sources.index') }}">
                                {{ $isUrdu ? 'تمام قانونی مصادر دیکھیں' : 'View all legal sources' }}
                            </a>
                        </div>
                    @endif
                </div>
            @endif

            <div class="chat-thread" id="chat-thread">
                <div class="chat-thread__inner">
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
                        @php
                            $status = $message->role === 'assistant' ? ($statusMeta[$message->answer_status] ?? null) : null;
                        @endphp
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

                            <div class="chat-message__body" id="message-{{ $message->id }}">{{ $message->content }}</div>

                            @if ($message->role === 'assistant' && is_array($message->follow_ups ?? null) && $message->follow_ups !== [])
                                <div class="chat-followups">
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
                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>
                                        </svg>
                                        {{ $isUrdu ? 'کاپی کریں' : 'Copy' }}
                                    </button>
                                </div>
                            @endif
                        </article>
                    @endforeach

                    <div class="chat-loading" id="chat-loading" hidden>
                        <span class="chat-loading__dots" aria-hidden="true"><i></i><i></i><i></i></span>
                        <span class="chat-loading__text" id="chat-loading-text">{{ $thinkingText }}</span>
                    </div>
                </div>
            </div>

            <div class="chat-composer-wrap">
                <form method="post" action="{{ route('chat.store') }}" class="chat-composer" id="chat-composer">
                    @csrf

                    <div class="chat-composer__row">
                        <textarea
                            id="chat-question"
                            name="question"
                            rows="1"
                            placeholder="{{ $isUrdu ? 'Lawse سے سوال کریں…' : 'Ask Lawse anything…' }}"
                            aria-label="{{ $isUrdu ? 'سوال' : 'Question' }}"
                            required
                            minlength="5"
                            maxlength="4000"
                        ></textarea>

                        <button type="submit" class="chat-send" id="chat-submit"
                                aria-label="{{ $isUrdu ? 'بھیجیں' : 'Send' }}" title="{{ $isUrdu ? 'بھیجیں' : 'Send' }}">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M12 19V5M5 12l7-7 7 7"/>
                            </svg>
                        </button>
                    </div>

                    <div class="chat-composer__foot">
                        <div class="chat-composer__options">
                            <select name="jurisdiction" aria-label="{{ $isUrdu ? 'حکومتی علاقہ' : 'Jurisdiction' }}">
                                <option value="">{{ $isUrdu ? 'تمام علاقے' : 'All jurisdictions' }}</option>
                                @foreach (config('lawse.jurisdictions') as $jurisdiction)
                                    <option value="{{ $jurisdiction }}" @selected(($conversation?->jurisdiction ?? '') === $jurisdiction)>
                                        {{ str_replace('_', ' ', $jurisdiction) }}
                                    </option>
                                @endforeach
                            </select>

                            <select name="language" aria-label="{{ $isUrdu ? 'زبان' : 'Language' }}">
                                <option value="en" @selected(($conversation?->language ?? 'en') === 'en')>English</option>
                                <option value="ur" @selected(($conversation?->language ?? 'en') === 'ur')>اردو (Urdu)</option>
                            </select>
                        </div>

                        <span class="chat-composer__count" id="chat-count">0 / 4000</span>
                    </div>

                    <p class="chat-composer__disclaimer">
                        {{ $isUrdu ? '⏎ بھیجیں · Shift+⏎ نیا سطر · تحقیقی معاونت ہے، قانونی مشورہ نہیں۔' : '⏎ to send · Shift+⏎ for a new line · Research support, not legal advice.' }}
                    </p>
                </form>
            </div>
        </main>
    </div>
    </div>
@endsection

@push('scripts')
    <script>
        (function () {
            var app = document.querySelector('.chat-app');
            var input = document.getElementById('chat-question');
            var submit = document.getElementById('chat-submit');
            var thread = document.getElementById('chat-thread');
            var loading = document.getElementById('chat-loading');
            var loadingText = document.getElementById('chat-loading-text');
            var composer = document.getElementById('chat-composer');
            var count = document.getElementById('chat-count');

            var thinkingText = app ? app.getAttribute('data-thinking') : 'Lawse is answering…';
            var thinkingSlowText = app ? app.getAttribute('data-thinking-slow') : 'This can take a few seconds…';

            var slowTimer = null;

            function scrollThread() {
                if (thread) thread.scrollTo({ top: thread.scrollHeight, behavior: 'smooth' });
            }

            function focusComposer() {
                if (input) input.focus();
                scrollThread();
            }

            // Auto-expanding composer.
            if (input) {
                input.addEventListener('keydown', function (event) {
                    if (event.key !== 'Enter' || event.shiftKey || !composer) return;
                    event.preventDefault();
                    composer.requestSubmit();
                });

                // Global "/" focuses the composer when not already in a field.
                window.addEventListener('keydown', function (event) {
                    if (event.key !== '/') return;
                    var t = event.target;
                    if (t && (t.tagName === 'TEXTAREA' || t.tagName === 'INPUT' || t.isContentEditable)) return;
                    event.preventDefault();
                    if (input) input.focus();
                });

                var resize = function () {
                    input.style.height = 'auto';
                    input.style.height = Math.min(input.scrollHeight, 200) + 'px';
                };
                input.addEventListener('input', resize);

                var updateCount = function () {
                    var len = input.value.length;
                    count.textContent = len + ' / 4000';
                    count.classList.toggle('chat-composer__count--over', len > 3500);
                };
                input.addEventListener('input', function () { resize(); updateCount(); });
                resize();
                updateCount();
            }

            // Honest "thinking" indicator: show the dots immediately, then
            // soften the copy once the request is clearly taking a moment.
            // The page reloads back in with the answer, so no state leaks.
            if (composer) {
                composer.addEventListener('submit', function () {
                    if (submit) {
                        submit.disabled = true;
                        submit.classList.add('is-busy');
                    }
                    if (loading) loading.hidden = false;
                    if (loadingText) loadingText.textContent = thinkingText;

                    clearTimeout(slowTimer);
                    slowTimer = setTimeout(function () {
                        if (loadingText && !loading.hidden) {
                            loadingText.textContent = thinkingSlowText;
                        }
                    }, 4000);

                    scrollThread();
                });
            }

            // Land at the latest exchange when the page reloads back.
            if (thread && thread.querySelector('.chat-message')) {
                requestAnimationFrame(function () {
                    thread.scrollTo({ top: thread.scrollHeight });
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
                            input.dispatchEvent(new Event('input'));
                            focusComposer();
                        }
                    });
                }
            );

            // "Rephrase" action on the no-evidence notice.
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

            // Copy-to-clipboard with a fallback for non-secure contexts.
            function fallbackCopy(text, done) {
                var area = document.createElement('textarea');
                area.value = text;
                area.style.position = 'fixed';
                area.style.opacity = '0';
                document.body.appendChild(area);
                area.select();
                try { done(); } catch (e) {}
                document.body.removeChild(area);
            }

            Array.prototype.forEach.call(
                document.querySelectorAll('.js-copy'),
                function (btn) {
                    btn.addEventListener('click', function () {
                        var target = document.getElementById(btn.getAttribute('data-target'));
                        if (!target) return;
                        var text = target.innerText;
                        var label = btn.querySelector('span') || btn;
                        var done = function () {
                            var original = label.textContent;
                            label.textContent = '✓ {{ $isUrdu ? "کاپی ہو گیا" : "Copied" }}';
                            setTimeout(function () { label.textContent = original; }, 1600);
                        };
                        if (navigator.clipboard && navigator.clipboard.writeText) {
                            navigator.clipboard.writeText(text).then(done, function () {
                                fallbackCopy(text, done);
                            });
                        } else {
                            fallbackCopy(text, done);
                        }
                    });
                }
            );
        })();
    </script>
@endpush

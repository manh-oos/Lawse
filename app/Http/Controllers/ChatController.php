<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\MessageCitation;
use App\Services\LegalAnswerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class ChatController extends Controller
{
    /**
     * The cookie that identifies this guest browser. The JSON value is
     * {"visitor": <uuid>, "active": <conversation id|null>}.
     */
    protected const SESSION_COOKIE = 'lawse_session';

    /**
     * Show the legal assistant interface. The chatbot is the home page:
     * guests and judges start here with zero friction — no login.
     */
    public function index(Request $request): Response
    {
        $identity = $this->identity($request);

        $conversation = $this->activeConversation($identity);

        $messages = $conversation?->messages()->with('citations.chunk.document')->latest('id')->limit(50)->get() ?? collect();

        $response = response()->view('pages.chat', [
            'conversation' => $conversation,
            'messages'     => $messages,
            'history'      => $this->ownConversations($identity),
        ]);

        // Persist the visitor identity so the sidebar history survives
        // across requests (including first-visit mints).
        return $response->withCookie(
            $this->sessionCookie($this->cookieValue($identity, $conversation?->id))
        );
    }

    /**
     * Submit a legal question and display the evidence-backed result.
     */
    public function store(Request $request, LegalAnswerService $answers): RedirectResponse
    {
        $validated = $request->validate([
            'question'     => ['required', 'string', 'min:5', 'max:4000'],
            'jurisdiction' => ['nullable', 'string', 'in:'.implode(',', config('lawse.jurisdictions'))],
            'language'     => ['nullable', 'string', 'in:'.implode(',', config('lawse.languages'))],
        ]);

        $identity = $this->identity($request);

        // Continue the thread the user is looking at, or start one for them.
        $conversation = $this->activeConversation($identity, true);

        // Keep the conversation's jurisdiction/language current with the request.
        $conversation->fill([
            'jurisdiction' => $validated['jurisdiction'] ?? $conversation->jurisdiction,
            'language'     => $validated['language'] ?? $conversation->language,
        ])->save();

        // Give the conversation a human-readable sidebar label from its first question.
        if ($conversation->title === null) {
            $conversation->title = Str::limit($validated['question'], 48, '');
            $conversation->save();
        }

        $result = $answers->ask($conversation, $validated['question']);

        $request->session()->flash('chat_result', [
            'message_id'    => $result['message']->id,
            'status'        => $result['status'],
            'citations'     => $result['citations']->map(fn ($c) => [
                'chunk_id'    => $c->legal_chunk_id,
                'document_id' => $c->chunk?->legal_document_id,
                'score'       => $c->relevance_score,
                'section'     => $c->chunk?->section_number,
                'heading'     => $c->chunk?->heading,
            ])->values()->all(),
            'evidence'      => $result['evidence']->map(fn ($row) => [
                'title'    => $row['document']?->title,
                'heading'  => $row['chunk']->heading,
                'section'  => $row['chunk']->section_number,
                'content'  => $row['chunk']->content,
                'score'    => $row['score'],
                'document' => $row['document']?->id,
            ])->values()->all(),
        ]);

        $cookie = $this->cookieValue($identity, $conversation->id);

        return redirect()
            ->route('chat.show')
            ->withCookie($this->sessionCookie($cookie));
    }

    /**
     * Start a fresh conversation thread for this visitor.
     */
    public function new(Request $request): RedirectResponse
    {
        $identity = $this->identity($request);

        $conversation = Conversation::create([
            'session_id' => $identity['visitor'],
            'language'   => $identity['language'],
            'title'      => null,
        ]);

        return $this->switchTo($request, $conversation);
    }

    /**
     * Switch the visitor back to one of their own threads.
     */
    public function switch(Request $request, Conversation $conversation): RedirectResponse
    {
        $identity = $this->identity($request);

        if ($conversation->session_id !== $identity['visitor']) {
            abort(404);
        }

        return $this->switchTo($request, $conversation);
    }

    /**
     * Delete one of the visitor's own conversations (and its messages).
     */
    public function destroy(Request $request, Conversation $conversation): RedirectResponse
    {
        $identity = $this->identity($request);

        if ($conversation->session_id !== $identity['visitor']) {
            abort(404);
        }

        $conversation->delete();

        $cookie = $this->cookieValue($identity, null);

        return redirect()
            ->route('chat.show')
            ->withCookie($this->sessionCookie($cookie));
    }

    /**
     * Point the session cookie at the given conversation and redirect home.
     */
    protected function switchTo(Request $request, Conversation $conversation): RedirectResponse
    {
        $identity = $this->identity($request);

        return redirect()
            ->route('chat.show')
            ->withCookie($this->sessionCookie($this->cookieValue($identity, $conversation->id)));
    }

    /**
     * Read or mint the visitor identity from the session cookie.
     *
     * @return array{visitor: string, active: int|null, language: string}
     */
    protected function identity(Request $request): array
    {
        $raw = $request->cookie(self::SESSION_COOKIE);

        if (is_string($raw)) {
            $data = json_decode($raw, true);

            if (is_array($data) && filled($data['visitor'] ?? null)) {
                return [
                    'visitor'  => (string) $data['visitor'],
                    'active'   => isset($data['active']) && $data['active'] !== null ? (int) $data['active'] : null,
                    'language' => ($data['language'] ?? 'en') === 'ur' ? 'ur' : 'en',
                ];
            }
        }

        // First visit: mint a stable visitor id.
        return [
            'visitor'  => Str::uuid()->toString(),
            'active'   => null,
            'language' => 'en',
        ];
    }

    /**
     * The visitor's currently active conversation, optionally creating
     * one on the first visit.
     */
    protected function activeConversation(array $identity, bool $create = false): ?Conversation
    {
        $conversation = null;

        if ($identity['active'] !== null) {
            $conversation = Conversation::where('session_id', $identity['visitor'])
                ->whereKey($identity['active'])
                ->first();
        }

        if ($conversation === null && $create) {
            $conversation = Conversation::create([
                'session_id' => $identity['visitor'],
                'language'   => $identity['language'],
            ]);
        }

        return $conversation;
    }

    /**
     * All conversations belonging to this visitor, newest first.
     * Threads without a stored title get an in-memory label from their
     * first question (kept off the database so the GET stays read-only).
     *
     * @return Collection<int, Conversation>
     */
    protected function ownConversations(array $identity): Collection
    {
        $items = Conversation::where('session_id', $identity['visitor'])
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return $items->map(function (Conversation $conversation) {
            if ($conversation->title === null) {
                $first = $conversation->messages()
                    ->where('role', 'user')
                    ->orderBy('id')
                    ->first();

                $conversation->title = $first ? Str::limit($first->content, 48, '') : 'New chat';
            }

            return $conversation;
        });
    }

    /**
     * Build the JSON value stored in the session cookie.
     */
    protected function cookieValue(array $identity, ?int $activeConversationId): string
    {
        return json_encode([
            'visitor'  => $identity['visitor'],
            'active'   => $activeConversationId,
            'language' => $identity['language'],
        ]);
    }

    /**
     * A 30-day session cookie.
     */
    protected function sessionCookie(string $value)
    {
        return cookie(self::SESSION_COOKIE, $value, 60 * 24 * 30);
    }
}

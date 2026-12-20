<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Judges must reach the chatbot at "/" with zero friction: no login,
 * no admin gate, no extra pages. The page renders the sidebar, the
 * composer and starter prompts for a fresh unauthenticated visitor.
 */
class ChatRouteTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_gets_chat_page_directly_at_root(): void
    {
        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('chat-sidebar', false);
        $response->assertSee('chat-composer', false);
        $response->assertSee('chat-prompts', false);
        $response->assertSee('chat-question', false);

        // A stable visitor identity is issued for the guest.
        $lawseCookie = $response->getCookie('lawse_session');
        $this->assertNotNull($lawseCookie);
        $payload = json_decode($lawseCookie->getValue(), true);
        $this->assertArrayHasKey('visitor', $payload);
        $this->assertNotEmpty($payload['visitor']);
    }

    public function test_admin_and_landing_pages_are_gone(): void
    {
        $this->get('/admin/documents')->assertNotFound();
        $this->get('/home')->assertNotFound();
    }

    public function test_guest_can_start_a_new_conversation(): void
    {
        $response = $this->post('/conversations/new');

        $response->assertRedirect('/');

        // A new visitor identity (and active conversation) is issued.
        $lawseCookie = $response->getCookie('lawse_session');
        $this->assertNotNull($lawseCookie);
        $payload = json_decode($lawseCookie->getValue(), true);
        $this->assertArrayHasKey('visitor', $payload);
        $this->assertNotEmpty($payload['active']);

        $this->assertSame(1, \App\Models\Conversation::count());
    }

    public function test_guest_can_post_a_question(): void
    {
        Http::fake();

        $response = $this->post('/chat', [
            'question'     => 'What are the rights of a tenant under the Rent Control laws of Punjab?',
            'jurisdiction' => 'punjab',
            'language'     => 'en',
        ]);

        $response->assertRedirect('/');
        $response->assertSessionHas('chat_result');

        $this->assertSame(1, \App\Models\Conversation::count());
        // One user question plus one assistant reply.
        $this->assertSame(2, \App\Models\Message::count());
    }
}

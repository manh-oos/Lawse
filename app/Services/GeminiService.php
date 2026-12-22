<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Thin wrapper around the Google Gemini REST API.
 *
 * Keeps the actual HTTP call logic in one place so controllers and
 * other services don't need to know endpoint shapes or header names.
 */
class GeminiService
{
    /**
     * The raw API key (never serialized, never exposed to views).
     */
    protected string $apiKey;

    /**
     * The chat model identifier, e.g. "gemini-2.5-flash".
     */
    protected string $chatModel;

    /**
     * The embedding model identifier, e.g. "text-embedding-005".
     */
    protected string $embeddingModel;

    /**
     * Configured HTTP client ready for calls.
     */
    protected PendingRequest $client;

    /**
     * Create the service instance, binding configuration.
     */
    public function __construct()
    {
        $this->apiKey        = config('gemini.key');
        $this->chatModel     = config('gemini.chat_model');
        $this->embeddingModel = config('gemini.embedding_model');
        $this->client        = Http::baseUrl(config('gemini.http_client.base_url'))
            ->timeout(config('gemini.http_client.timeout'))
            ->withHeaders([
                'x-goog-api-key' => $this->apiKey,
            ]);
    }

    /**
     * Whether the service is usable (key present and non-empty).
     */
    public function available(): bool
    {
        return filled($this->apiKey);
    }

    /**
     * Generate a single chat completion.
     *
     * @param  array<int, array{role: string, parts: array<int, array{text: string}>}>  $contents
     * @param  float|null  $temperature
     * @return array{content: string, raw: array}
     */
    public function chat(array $contents, ?float $temperature = 0.2): array
    {
        if (! $this->available()) {
            throw new \RuntimeException('Gemini API key is not configured.');
        }

        $response = $this->client
            ->post("models/{$this->chatModel}:generateContent", [
                'contents'         => $contents,
                'generationConfig' => [
                    'temperature' => $temperature,
                    'topP'        => 0.95,
                    'topK'        => 40,
                    'maxOutputTokens' => 2048,
                ],
            ]);

        if ($response->failed()) {
            throw new \RuntimeException(
                "Gemini chat request failed [{$response->status()}]: {$response->body()}"
            );
        }

        $data = $response->json();

        $content = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';

        return [
            'content' => $content,
            'raw'     => $data,
        ];
    }

    /**
     * Generate embeddings for a batch of texts.
     *
     * @param  array<int, string>  $texts
     * @return array<int, array<int, float>>
     */
    public function embed(array $texts): array
    {
        if (! $this->available()) {
            throw new \RuntimeException('Gemini API key is not configured.');
        }

        $response = $this->client
            ->post("models/{$this->embeddingModel}:batchEmbedContents", [
                'requests' => array_map(
                    fn (string $text) => ['content' => ['parts' => [['text' => $text]]]],
                    $texts
                ),
            ]);

        if ($response->failed()) {
            throw new \RuntimeException(
                "Gemini embedding request failed [{$response->status()}]: {$response->body()}"
            );
        }

        $data = $response->json();

        return array_map(
            fn (array $embedding) => $embedding['values'] ?? [],
            $data['embeddings'] ?? []
        );
    }

    /**
     * Generate embeddings for a single text.
     *
     * @return array<int, float>
     */
    public function embedOne(string $text): array
    {
        return $this->embed([$text])[0] ?? [];
    }
}

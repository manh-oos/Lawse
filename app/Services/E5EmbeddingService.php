<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Throwable;

class E5EmbeddingService
{
    protected int $dimensions;
    protected string $queryPrefix;
    protected string $driver;
    protected string $endpoint;
    protected LocalOnnxEmbedder $onnx;

    public function __construct(?LocalOnnxEmbedder $onnx = null)
    {
        $this->dimensions  = (int) config('lawse.vector.dimensions');
        $this->queryPrefix = (string) config('lawse.vector.query_embedding.query_prefix');
        $this->driver      = (string) config('lawse.vector.query_embedding.driver', 'onnx');
        $this->endpoint    = (string) config('lawse.vector.query_embedding.endpoint');
        $this->onnx        = $onnx ?? app(LocalOnnxEmbedder::class);
    }

    public function available(): bool
    {
        if ($this->driver === 'onnx') {
            return $this->onnx->available();
        }

        return filled($this->endpoint);
    }

    /**
     * @return array<int, float>
     */
    public function embedQuery(string $query): array
    {
        if ($this->driver === 'onnx') {
            try {
                return $this->validateVector($this->onnx->embed($this->applyPrefix($query)));
            } catch (Throwable $e) {
                \Log::warning('Lawse: local ONNX query embedding failed.', [
                    'error' => $e->getMessage(),
                ]);

                return [];
            }
        }

        if (! filled($this->endpoint)) {
            return [];
        }

        if ($this->isGradioEndpoint()) {
            return $this->validateVector($this->embedQueryViaGradio($query));
        }

        return $this->validateVector($this->embedQueryOneShot($query));
    }

    /**
     * @return array<int, float>
     */
    protected function embedQueryOneShot(string $query): array
    {
        $timeout = (int) config('lawse.vector.query_embedding.timeout', 20);
        $headers = ['Content-Type' => 'application/json'];

        if (filled($apiKey = config('lawse.vector.query_embedding.api_key'))) {
            $headers['Authorization'] = "Bearer {$apiKey}";
        }

        $response = Http::asJson()
            ->withHeaders($headers)
            ->timeout($timeout)
            ->post($this->endpoint, [
                'inputs' => $this->applyPrefix($query),
            ]);

        if ($response->failed()) {
            \Log::warning('Lawse: e5-small query embedding request failed.', [
                'status' => $response->status(),
            ]);

            return [];
        }

        return $this->extractVector($response->json() ?? []);
    }

    /**
     * @return array<int, float>
     */
    protected function embedQueryViaGradio(string $query): array
    {
        $timeout = (int) config('lawse.vector.query_embedding.timeout', 20);
        $headers = ['Content-Type' => 'application/json'];

        if (filled($apiKey = config('lawse.vector.query_embedding.api_key'))) {
            $headers['Authorization'] = "Bearer {$apiKey}";
        }

        $response = Http::asJson()
            ->withHeaders($headers)
            ->timeout($timeout)
            ->post($this->endpoint, ['data' => [$this->applyPrefix($query)]]);

        if ($response->failed()) {
            \Log::warning('Lawse: gradio embedding submit failed.', [
                'status' => $response->status(),
            ]);

            return [];
        }

        $eventId = $response->json('event_id');

        if (! is_string($eventId) || $eventId === '') {
            \Log::warning('Lawse: gradio response carried no event_id.');

            return [];
        }

        $stream = Http::timeout($timeout)->get(rtrim($this->endpoint, '/') . '/' . $eventId);

        if ($stream->failed()) {
            \Log::warning('Lawse: gradio embedding event stream failed.', [
                'status' => $stream->status(),
            ]);

            return [];
        }

        return $this->extractGradioVector((string) $stream->body());
    }

    protected function isGradioEndpoint(): bool
    {
        return str_contains($this->endpoint, '/gradio_api/call/')
            || str_contains($this->endpoint, '/call/');
    }

    /**
     * @return array<int, float>
     */
    protected function extractGradioVector(string $body): array
    {
        foreach (explode("\n", $body) as $line) {
            $line = trim($line);

            if (! str_starts_with($line, 'data:')) {
                continue;
            }

            $payload = json_decode(substr($line, 5), true);

            if (! is_array($payload) || $payload === []) {
                continue;
            }

            foreach ($payload as $item) {
                if (is_string($item)) {
                    $decoded = json_decode($item, true);

                    if (is_array($decoded)) {
                        $vector = $this->normalizeVector($decoded);
                        if ($vector !== []) {
                            return $vector;
                        }
                    }
                    continue;
                }

                if (is_array($item)) {
                    $vector = $this->normalizeVector($item);
                    if ($vector !== []) {
                        return $vector;
                    }
                }
            }

            if (array_is_list($payload)) {
                $vector = $this->normalizeVector($payload);
                if ($vector !== []) {
                    return $vector;
                }
            }
        }

        \Log::warning('Lawse: gradio event stream carried no parseable vector.');

        return [];
    }

    /**
     * @param  array<int, float>  $vector
     * @return array<int, float>
     */
    protected function validateVector(array $vector): array
    {
        if (count($vector) !== $this->dimensions) {
            \Log::warning('Lawse: e5-small returned a vector of unexpected size.', [
                'expected' => $this->dimensions,
                'actual'   => count($vector),
            ]);

            return [];
        }

        return $vector;
    }

    protected function applyPrefix(string $query): string
    {
        return $this->queryPrefix !== ''
            ? rtrim($this->queryPrefix, ' \t') . ' ' . $query
            : $query;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<int, float>
     */
    protected function extractVector(array $payload): array
    {
        if (isset($payload['data'][0]['embedding']) && is_array($payload['data'][0]['embedding'])) {
            return $this->normalizeVector($payload['data'][0]['embedding']);
        }

        if (isset($payload['embeddings']) && is_array($payload['embeddings'])) {
            return $this->normalizeVector($payload['embeddings']);
        }

        if (array_is_list($payload) && $payload !== []) {
            return $this->normalizeVector($payload);
        }

        return [];
    }

    /**
     * @param  array<int|string, mixed>  $candidate
     * @return array<int, float>
     */
    protected function normalizeVector(array $candidate): array
    {
        if ($candidate === []) {
            return [];
        }

        if (isset($candidate[0]) && is_array($candidate[0])) {
            return array_map('floatval', $candidate[0]);
        }

        if (array_is_list($candidate)) {
            return array_map('floatval', $candidate);
        }

        return [];
    }
}
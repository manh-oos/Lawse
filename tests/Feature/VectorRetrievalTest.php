<?php

namespace Tests\Feature;

use App\Models\LegalChunk;
use App\Models\LegalDocument;
use App\Services\E5EmbeddingService;
use App\Services\VectorRetrievalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Covers the hybrid vector pipeline: the e5-small query embedding is
 * fetched from the Hugging Face Inference endpoint and the similarity
 * search runs against the Pinecone Cloud index. Both HTTP calls are
 * faked, so no network or database corpus is required. Pinecone
 * matches upsert lightweight legal_documents / legal_chunks rows so
 * the citation pipeline works without a pre-seeded corpus.
 */
class VectorRetrievalTest extends TestCase
{
    use RefreshDatabase;

    protected const E5_URL = 'http://e5.test/embed';

    /**
     * A free Gradio Space predict endpoint. Ends with /gradio_api/call/predict,
     * so the service takes the two-step POST + SSE flow.
     */
    protected const GRADIO_URL = 'http://gradio.test/gradio_api/call/predict';

    protected const PINECONE_QUERY_URL = 'http://pinecone.test/query';

    /**
     * Enable every switch the pipeline needs and point it at the
     * faked URLs (both services read config at construction time).
     */
    protected function configureEngine(): void
    {
        config()->set('lawse.vector.enabled', true);
        config()->set('lawse.pinecone.host', 'http://pinecone.test');
        config()->set('lawse.pinecone.api_key', 'test-pinecone-key');
        // These tests exercise the HTTP endpoint flow, so pin the driver
        // to the endpoint rather than the local ONNX model.
        config()->set('lawse.vector.query_embedding.driver', 'endpoint');
        config()->set('lawse.vector.query_embedding.endpoint', self::E5_URL);
        config()->set('lawse.vector.query_embedding.api_key', 'test-hf-key');
    }

    protected function makeService(): VectorRetrievalService
    {
        return new VectorRetrievalService(new E5EmbeddingService);
    }

    /**
     * @return array<int, float>
     */
    protected function vector(int $dimensions = 384, float $value = 0.05): array
    {
        return array_fill(0, $dimensions, $value);
    }

    /**
     * Fake the e5 endpoint returning a flat OpenAI-style embedding.
     *
     * @param array<int, float> $vector
     */
    protected function fakeE5Response(array $vector, int $status = 200): void
    {
        Http::fake([
            self::E5_URL => Http::response(['data' => [['embedding' => $vector]]], $status),
            self::PINECONE_QUERY_URL => Http::response($this->pineconeResults()),
        ]);
    }

    /**
     * Default Pinecone payload: two matches, one above and one below
     * the 0.10 min_score threshold.
     */
    protected function pineconeResults(): array
    {
        return [
            'results' => [
                [
                    'id'    => 'pc-1',
                    'score' => 0.91,
                    'metadata' => [
                        'title'                => 'The Constitution of Islamic Republic of Pakistan, 1973',
                        'source'               => 'lawse.pk',
                        'source_type'          => 'act',
                        'jurisdiction'         => 'federal',
                        'verification_status'  => 'verified',
                        'chunk_index'          => 3,
                        'section'              => '18',
                        'heading'              => 'Freedom of speech',
                        'text'                 => 'Every citizen shall have the right to freedom of speech and expression and there shall be freedom of assembly, not involving violence.',
                    ],
                ],
                [
                    'id'    => 'pc-2',
                    'score' => 0.04, // below the 0.10 minimum.
                    'metadata' => [
                        'title'      => 'Contract Act 1872',
                        'source_type' => 'act',
                        'text'       => 'A contract that is not enforceable by law is void.',
                    ],
                ],
            ],
        ];
    }

    public function test_retrieve_maps_pinecone_matches_to_evidence_rows(): void
    {
        $this->configureEngine();
        $this->fakeE5Response($this->vector());

        $results = $this->makeService()->retrieve('freedom of speech', 'federal', 10);

        $this->assertCount(1, $results, 'Only the match above min_score survives.');

        $row = $results[0];
        $this->assertInstanceOf(LegalChunk::class, $row['chunk']);
        $this->assertSame(0.91, $row['score']);
        $this->assertSame('pc-1', $row['chunk']->external_chunk_id);

        // Idempotent document + chunk upserts happened.
        $document = $this->findDocumentByTitle('The Constitution of Islamic Republic of Pakistan, 1973');
        $this->assertSame('act', $document->document_type);
        $this->assertSame('federal', $document->jurisdiction);
        $this->assertSame('verified', $document->verification_status);
        $this->assertSame('lawse.pk', $document->source_url);
        $this->assertSame($document->id, $row['chunk']->legal_document_id);
        $this->assertSame('Freedom of speech', $row['chunk']->heading);
        $this->assertSame('18', $row['chunk']->section_number);
        $this->assertSame(3, $row['chunk']->chunk_index);

        // The low-score match was filtered out, not upserted.
        $this->assertNull(LegalChunk::query()->where('external_chunk_id', 'pc-2')->first());

        // The Pinecone request carried the query vector and headers.
        Http::assertSent(function ($request) {
            $payload = json_decode($request->body(), true);

            return $request->url() === self::PINECONE_QUERY_URL
                && $request->hasHeader('Api-Key', 'test-pinecone-key')
                && $payload['includeMetadata'] === true
                && $payload['topK'] === 15
                && count($payload['vector']) === 384;
        });
    }

    public function test_retrieve_handles_two_dimensional_embedding_payloads(): void
    {
        $this->configureEngine();

        // HuggingFace shape: {"embeddings": [[...]]} — 2D, first row used.
        Http::fake([
            self::E5_URL => Http::response(['embeddings' => [$this->vector()]]),
            self::PINECONE_QUERY_URL => Http::response($this->pineconeResults()),
        ]);

        $results = $this->makeService()->retrieve('freedom of speech');

        $this->assertCount(1, $results);
        $this->assertSame('pc-1', $results[0]['chunk']->external_chunk_id);
    }

    public function test_retrieve_sends_inputs_payload_with_query_prefix(): void
    {
        $this->configureEngine();
        config()->set('lawse.vector.query_embedding.query_prefix', 'query:');

        $vector = $this->vector();

        // The dedicated embed-service returns the bare float array.
        Http::fake([
            self::E5_URL => Http::response($vector),
            self::PINECONE_QUERY_URL => Http::response($this->pineconeResults()),
        ]);

        $results = $this->makeService()->retrieve('freedom of speech');

        $this->assertCount(1, $results);
        $this->assertSame('pc-1', $results[0]['chunk']->external_chunk_id);

        // The e5 request must carry {"inputs": "query: ..."} — one JSON
        // field, no options block, no Gradio data array.
        Http::assertSent(function ($request) {
            $payload = json_decode($request->body(), true);

            return $request->url() === self::E5_URL
                && $request->method() === 'POST'
                && ($payload['inputs'] ?? null) === 'query: freedom of speech'
                && $payload === ['inputs' => 'query: freedom of speech'];
        });
    }

    public function test_retrieve_handles_gradio_sse_embedding_flow(): void
    {
        $this->configureEngine();
        config()->set('lawse.vector.query_embedding.endpoint', self::GRADIO_URL);

        $vector = $this->vector();
        $inner = json_encode($vector);
        $eventId = 'evt-42';

        Http::fake([
            self::GRADIO_URL => Http::response(['event_id' => $eventId]),
            self::GRADIO_URL.'/'.$eventId => Http::response("event: complete\ndata: [{$inner}]\n\n"),
            self::PINECONE_QUERY_URL => Http::response($this->pineconeResults()),
        ]);

        $results = $this->makeService()->retrieve('freedom of speech');

        $this->assertCount(1, $results);
        $this->assertSame('pc-1', $results[0]['chunk']->external_chunk_id);

        Http::assertSent(function ($request) {
            $payload = json_decode($request->body(), true);

            return $request->url() === self::GRADIO_URL
                && $request->method() === 'POST'
                && $payload['data'][0] === 'query: freedom of speech';
        });

        Http::assertSent(fn ($request) => $request->url() === self::GRADIO_URL.'/'.$eventId
            && $request->method() === 'GET');
    }

    public function test_retrieve_gradio_fallback_to_inline_vector_string(): void
    {
        $this->configureEngine();
        config()->set('lawse.vector.query_embedding.endpoint', self::GRADIO_URL);

        $vector = $this->vector();
        $eventId = 'evt-77';
        $body = "data: [".json_encode($vector)."]\n";

        Http::fake([
            self::GRADIO_URL => Http::response(['event_id' => $eventId]),
            self::GRADIO_URL.'/'.$eventId => Http::response($body),
            self::PINECONE_QUERY_URL => Http::response($this->pineconeResults()),
        ]);

        $results = $this->makeService()->retrieve('freedom of speech');

        $this->assertCount(1, $results);
        $this->assertSame('pc-1', $results[0]['chunk']->external_chunk_id);
    }

    public function test_retrieve_gradio_returns_nothing_when_event_stream_fails(): void
    {
        $this->configureEngine();
        config()->set('lawse.vector.query_embedding.endpoint', self::GRADIO_URL);

        $eventId = 'evt-fail';

        Http::fake([
            self::GRADIO_URL => Http::response(['event_id' => $eventId]),
            self::GRADIO_URL.'/'.$eventId => Http::response(['error' => 'stream lost'], 500),
            self::PINECONE_QUERY_URL => Http::response($this->pineconeResults()),
        ]);

        $this->assertSame(0, $this->makeService()->retrieve('freedom of speech')->count());
    }

    public function test_retrieve_accepts_bare_vector_response(): void
    {
        $this->configureEngine();

        Http::fake([
            self::E5_URL => Http::response($this->vector()),
            self::PINECONE_QUERY_URL => Http::response($this->pineconeResults()),
        ]);

        $results = $this->makeService()->retrieve('freedom of speech');

        $this->assertCount(1, $results);
        $this->assertSame('pc-1', $results[0]['chunk']->external_chunk_id);
    }

    public function test_retrieve_rejects_bare_vector_of_wrong_length(): void
    {
        $this->configureEngine();

        Http::fake([
            self::E5_URL => Http::response([0.1, 0.2, 0.3]),
            self::PINECONE_QUERY_URL => Http::response($this->pineconeResults()),
        ]);

        $this->assertSame(0, $this->makeService()->retrieve('test question')->count());
    }

    public function test_retrieve_normalizes_unknown_metadata_values(): void
    {
        $this->configureEngine();

        Http::fake([
            self::E5_URL => Http::response(['data' => [['embedding' => $this->vector()]]]),
            self::PINECONE_QUERY_URL => Http::response([
                'results' => [
                    [
                        'id'    => 'pc-x',
                        'score' => 0.8,
                        'metadata' => [
                            'title'               => 'Odd Metadata Act',
                            'source_type'         => 'not-a-real-type',
                            'jurisdiction'        => 'not-a-place',
                            'verification_status' => 'weird',
                            'text'                => 'The only provision this index carries.',
                        ],
                    ],
                ],
            ]),
        ]);

        $results = $this->makeService()->retrieve('odd metadata');

        $this->assertCount(1, $results);
        $document = $this->findDocumentByTitle('Odd Metadata Act');
        $this->assertSame('other', $document->document_type);
        // Unknown/missing jurisdictions fall back to 'federal' (NOT NULL column).
        $this->assertSame('federal', $document->jurisdiction);
        $this->assertSame('unverified', $document->verification_status);
    }

    public function test_retrieve_returns_nothing_when_pinecone_fails(): void
    {
        $this->configureEngine();

        Http::fake([
            self::E5_URL => Http::response(['data' => [['embedding' => $this->vector()]]]),
            self::PINECONE_QUERY_URL => Http::response(['error' => 'boom'], 500),
        ]);

        $this->assertSame(0, $this->makeService()->retrieve('test question')->count());
        $this->assertSame(0, LegalChunk::count());
    }

    public function test_retrieve_returns_nothing_when_pinecone_has_no_results(): void
    {
        $this->configureEngine();

        Http::fake([
            self::E5_URL => Http::response(['data' => [['embedding' => $this->vector()]]]),
            self::PINECONE_QUERY_URL => Http::response(['results' => []]),
        ]);

        $this->assertSame(0, $this->makeService()->retrieve('test question')->count());
    }

    public function test_retrieve_returns_nothing_when_embedding_endpoint_fails(): void
    {
        $this->configureEngine();

        Http::fake([
            self::E5_URL => Http::response(['error' => 'upstream down'], 500),
            self::PINECONE_QUERY_URL => Http::response($this->pineconeResults()),
        ]);

        $this->assertSame(0, $this->makeService()->retrieve('test question')->count());

        // Pinecone was never reached when embedding failed.
        $this->assertEmpty(Http::recorded(
            fn ($request, $response) => $request->url() === self::PINECONE_QUERY_URL
        ), 'Pinecone should not be queried when the e5 embedding fails.');
    }

    public function test_retrieve_rejects_wrong_dimension_embedding_responses(): void
    {
        $this->configureEngine();

        Http::fake([
            self::E5_URL => Http::response(['data' => [['embedding' => [1.0, 0.0, 0.0, 0.0]]]]),
            self::PINECONE_QUERY_URL => Http::response($this->pineconeResults()),
        ]);

        // 4-D vector against a 384-D index: rejected, clean fallback.
        $this->assertSame(0, $this->makeService()->retrieve('test question')->count());
    }

    public function test_retrieve_returns_nothing_when_endpoint_unconfigured(): void
    {
        $this->configureEngine();
        config()->set('lawse.vector.query_embedding.endpoint', '');

        $this->assertSame(0, $this->makeService()->retrieve('test question')->count());
    }

    public function test_is_available_requires_full_configuration(): void
    {
        // Blank every switch so no .env values leak in: unavailable.
        config()->set('lawse.vector.enabled', false);
        config()->set('lawse.pinecone.host', '');
        config()->set('lawse.pinecone.api_key', '');
        config()->set('lawse.vector.query_embedding.endpoint', '');
        $this->assertFalse($this->makeService()->isAvailable());

        // e5 endpoint set, but no Pinecone host or key: still unavailable.
        config()->set('lawse.vector.enabled', true);
        config()->set('lawse.vector.query_embedding.endpoint', self::E5_URL);
        $this->assertFalse($this->makeService()->isAvailable());

        config()->set('lawse.pinecone.host', 'http://pinecone.test');
        $this->assertFalse($this->makeService()->isAvailable());

        // Fully configured: available.
        config()->set('lawse.pinecone.api_key', 'test-pinecone-key');
        $this->assertTrue($this->makeService()->isAvailable());

        // Disabled: never available.
        config()->set('lawse.vector.enabled', false);
        $this->assertFalse($this->makeService()->isAvailable());
    }

    /**
     * @return LegalDocument|mixed
     */
    protected function findDocumentByTitle(string $title)
    {
        return LegalDocument::query()->where('title', $title)->first();
    }
}

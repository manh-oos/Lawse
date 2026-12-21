<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Lawse platform configuration
    |--------------------------------------------------------------------------
    |
    | Central, non-secret configuration for the Lawse legal assistance
    | platform. Domain vocabularies live here so models, controllers and
    | validation rules share a single source of truth.
    |
    */

    // The private filesystem disk that stores uploaded legal documents.
    'storage_disk' => 'legal_documents',

    // Maximum uploaded document size, in kilobytes (20 MB).
    'max_upload_kb' => 20 * 1024,

    'document_types' => \App\Models\LegalDocument::DOCUMENT_TYPES,

    'jurisdictions' => \App\Models\LegalDocument::JURISDICTIONS,

    'verification_statuses' => \App\Models\LegalDocument::VERIFICATION_STATUSES,

    'languages' => \App\Models\Conversation::LANGUAGES,

    /*
    | Simple administrative gate.
    |
    | The admin area is protected by a single credential pair read from the
    | environment. This is intentionally a simple mechanism for the
    | foundation stage; replace with full user/role authentication when
    | the platform grows. Leave both values empty to keep the admin area
    | completely closed.
    */
    'admin_email' => env('ADMIN_EMAIL', ''),
    'admin_password' => env('ADMIN_PASSWORD', ''),

    /*
    | Chunking limits used by the ChunkingService.
    */
    'chunk' => [
        // Target maximum characters per chunk, soft limit.
        'max_chars' => 1200,

        // Minimum characters a chunk should reach before it is kept.
        'min_chars' => 40,
    ],

    /*
    |-----------------------------------------------------------------------
    | Vector retrieval (multilingual-e5-small, 384 dimensions, Pinecone)
    |-----------------------------------------------------------------------
    |
    | 131k e5-small embeddings live in a Pinecone Cloud index. The corpus
    | is NOT stored in MySQL — MySQL keeps only conversations, messages
    | and message_citations. Query text is embedded at request time via
    | the Hugging Face Inference API (intfloat/multilingual-e5-small,
    | 384 dimensions) and sent to Pinecone for similarity search.
    |
    | 'enabled' is OFF by default: keyword retrieval remains the active
    | engine until the live Pinecone + e5 pipeline is tested. When
    | enabled, vector results win; if Pinecone or the embedding
    | endpoint fails or returns nothing, keyword retrieval still
    | answers, so functionality is never lost.
    |
    */
    'vector' => [
        'enabled' => env('LAWSE_VECTOR_ENABLED', false),

        // The embedding model the Pinecone index was built with.
        'model' => env('LAWSE_VECTOR_MODEL', 'multilingual-e5-small'),

        'dimensions' => 384,

        // Minimum similarity for a Pinecone match to be returned.
        'min_score' => 0.10,

        // How many chunks a retrieval returns.
        'results_limit' => 10,

        // Rows written per chunked transaction during imports.
        'import_batch_size' => 500,

        // Hugging Face Inference API endpoint exposing the e5-small model.
        // The query is POSTed here one-shot (OpenAI/HF JSON shape) or,
        // for a Gradio Space, via the two-step POST + SSE flow.
        'query_embedding' => [
            'driver' => env('LAWSE_E5_EMBEDDING_DRIVER', 'onnx'),
            'endpoint' => env('LAWSE_E5_EMBEDDING_ENDPOINT', ''),
            'api_key' => env('LAWSE_E5_EMBEDDING_API_KEY', ''),
            'timeout' => env('LAWSE_E5_EMBEDDING_TIMEOUT', 20),

            // e5 models expect an instruction prefix on queries.
            'query_prefix' => env('LAWSE_E5_QUERY_PREFIX', 'query:'),
        ],
    ],

    /*
    |-----------------------------------------------------------------------
    | Pinecone Cloud index hosting the law corpus vectors
    |-----------------------------------------------------------------------
    |
    | The 131k e5-small embeddings live in Pinecone, not in MySQL.
    | The host points at the index directly, so queries are POSTed
    | to rtrim(host, '/') . '/query' with the Api-Key header.
    |
    */
    'pinecone' => [
        'host' => env('PINECONE_HOST', ''),
        'api_key' => env('PINECONE_API_KEY', ''),
        'top_k' => (int) env('PINECONE_TOP_K', 15),
        'timeout' => (int) env('PINECONE_TIMEOUT', 20),
    ],

];

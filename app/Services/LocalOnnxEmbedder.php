<?php

namespace App\Services;

use Codewithkyrian\Tokenizers\Tokenizer;
use OnnxRuntime\InferenceSession;
use OnnxRuntime\OrtValue;
use RuntimeException;

class LocalOnnxEmbedder
{
    protected ?InferenceSession $session = null;
    protected ?Tokenizer $tokenizer = null;
    protected string $modelPath;
    protected string $tokenizerPath;
    protected int $maxLength;

    public function __construct()
    {
        $baseDir = storage_path('app/models/e5-small');
        $this->modelPath     = (string) config('lawse.vector.query_embedding.onnx_model_path', $baseDir . '/model.onnx');
        $this->tokenizerPath = (string) config('lawse.vector.query_embedding.onnx_tokenizer_path', $baseDir . '/tokenizer.json');
        $this->maxLength     = (int) config('lawse.vector.query_embedding.max_length', 512);
    }

    public function available(): bool
    {
        return extension_loaded('ffi')
            && is_file($this->modelPath)
            && is_file($this->tokenizerPath);
    }

    /**
     * @return array<int, float>
     */
    public function embed(string $text): array
    {
        if (! $this->available()) {
            throw new RuntimeException('Local ONNX model files or FFI extension are missing.');
        }

        $tokenizer = $this->tokenizer();
        $encoding  = $tokenizer->encode($text, null, true);

        $ids  = array_slice($encoding->ids, 0, $this->maxLength);
        $rawMask = $encoding->attention_mask ?? array_fill(0, count($encoding->ids), 1);
        $mask = array_slice($rawMask, 0, $this->maxLength);
        $type = array_slice($encoding->typeIds, 0, $this->maxLength);

        $seqLen = count($ids);
        if ($seqLen === 0) {
            return [];
        }

        if (count($type) !== $seqLen) {
            $type = array_fill(0, $seqLen, 0);
        }

        $session = $this->session();

        $inputs = [];
        foreach ($session->inputs() as $meta) {
            $name = $meta['name'];
            $inputs[$name] = match ($name) {
                'input_ids'      => OrtValue::fromArray([$ids], \OnnxRuntime\ElementType::Int64),
                'attention_mask' => OrtValue::fromArray([$mask], \OnnxRuntime\ElementType::Int64),
                'token_type_ids' => OrtValue::fromArray([$type], \OnnxRuntime\ElementType::Int64),
                default          => OrtValue::fromArray([array_fill(0, $seqLen, 0)], \OnnxRuntime\ElementType::Int64),
            };
        }

        $outputs = $session->run(null, $inputs);
        $firstOutput = reset($outputs);

        if ($firstOutput === false) {
            return [];
        }

        $tensor = $firstOutput->toArray();
        $pooled = $this->meanPool($tensor[0] ?? [], $mask);

        return $this->l2Normalize($pooled);
    }

    protected function session(): InferenceSession
    {
        if ($this->session === null) {
            $this->session = new InferenceSession($this->modelPath, intraOpNumThreads: 1, interOpNumThreads: 1);
        }

        return $this->session;
    }

    protected function tokenizer(): Tokenizer
    {
        if ($this->tokenizer === null) {
            $this->tokenizer = Tokenizer::fromFile($this->tokenizerPath);
        }

        return $this->tokenizer;
    }

    /**
     * @param  array<int, mixed>  $sequence
     * @param  array<int, int>    $mask
     * @return array<int, float>
     */
    protected function meanPool(array $sequence, array $mask): array
    {
        if ($sequence === []) {
            return [];
        }

        // Handle already-pooled 2D output [1][384]
        if (! is_array($sequence[0])) {
            return array_map('floatval', $sequence);
        }

        $hiddenSize = count($sequence[0]);
        $sum = array_fill(0, $hiddenSize, 0.0);
        $tokenCount = 0.0;

        foreach ($sequence as $idx => $tokenVec) {
            $m = (float) ($mask[$idx] ?? 0);
            if ($m <= 0.0) {
                continue;
            }
            $tokenCount += $m;
            for ($d = 0; $d < $hiddenSize; $d++) {
                $sum[$d] += ((float) $tokenVec[$d]) * $m;
            }
        }

        if ($tokenCount <= 0.0) {
            return $sum;
        }

        for ($d = 0; $d < $hiddenSize; $d++) {
            $sum[$d] /= $tokenCount;
        }

        return $sum;
    }

    /**
     * @param  array<int, float>  $vec
     * @return array<int, float>
     */
    protected function l2Normalize(array $vec): array
    {
        $normSq = 0.0;
        foreach ($vec as $v) {
            $normSq += $v * $v;
        }

        $norm = sqrt($normSq);
        if ($norm <= 1e-12) {
            return $vec;
        }

        return array_map(static fn (float $v): float => $v / $norm, $vec);
    }
}

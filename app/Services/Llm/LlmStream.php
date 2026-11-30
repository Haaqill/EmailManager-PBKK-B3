<?php

namespace App\Services\Llm;

use Closure;
use Generator;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * Pembaca stream SSE chat completions OpenAI-compatible.
 *
 * deltas() mengeluarkan potongan teks satu per satu. Setelah stream habis,
 * result() mengembalikan jawaban lengkap beserta model dan usage (bila
 * provider mengirimkannya lewat stream_options.include_usage).
 */
class LlmStream
{
    private string $content = '';

    private ?string $model = null;

    private ?int $promptTokens = null;

    private ?int $completionTokens = null;

    private bool $finished = false;

    /** @var array<int, array{id: ?string, name: string, arguments: string}> */
    private array $toolCalls = [];

    public function __construct(
        private readonly StreamInterface $body,
        public readonly string $provider,
        private readonly string $configModel,
        private readonly int|float $startedAt,
    ) {
    }

    /**
     * @param  (Closure(bool): void)|null  $onReasoning  dipanggil true saat model mulai
     *                                                   "berpikir" (reasoning_content/reasoning) dan false saat jawaban mulai
     * @return Generator<int, string>
     *
     * @throws LlmUnavailableException bila stream terputus atau tanpa jawaban
     */
    public function deltas(?Closure $onReasoning = null): Generator
    {
        $thinking = false;

        try {
            while (! $this->body->eof()) {
                $line = trim(Utils::readLine($this->body));
                if (! str_starts_with($line, 'data:')) {
                    continue;
                }

                $data = trim(substr($line, 5));
                if ($data === '[DONE]') {
                    break;
                }

                $chunk = json_decode($data, true);
                if (! is_array($chunk)) {
                    continue;
                }

                $this->absorbMetadata($chunk);

                $choiceDelta = $chunk['choices'][0]['delta'] ?? [];
                $reasoning = $choiceDelta['reasoning_content'] ?? $choiceDelta['reasoning'] ?? null;
                if (! $thinking && is_string($reasoning) && $reasoning !== '') {
                    $thinking = true;
                    $onReasoning?->__invoke(true);
                }

                $this->absorbToolCalls($choiceDelta['tool_calls'] ?? null);

                $delta = $choiceDelta['content'] ?? null;
                if (is_string($delta) && $delta !== '') {
                    if ($thinking) {
                        $thinking = false;
                        $onReasoning?->__invoke(false);
                    }

                    $this->content .= $delta;

                    yield $delta;
                }
            }
        } catch (RuntimeException $e) {
            throw new LlmUnavailableException('Stream LLM terputus.', previous: $e);
        }

        if (trim($this->content) === '' && $this->toolCalls() === []) {
            throw new LlmUnavailableException('Stream LLM selesai tanpa jawaban.');
        }

        $this->finished = true;
    }

    public function result(): LlmResult
    {
        if (! $this->finished) {
            throw new LlmUnavailableException('Stream LLM belum selesai.');
        }

        return new LlmResult(
            content: $this->content,
            model: $this->model ?? $this->configModel,
            provider: $this->provider,
            promptTokens: $this->promptTokens,
            completionTokens: $this->completionTokens,
            latencyMs: (int) round((hrtime(true) - $this->startedAt) / 1_000_000),
        );
    }

    /**
     * Tool call yang diminta model (gabungan potongan stream), urut sesuai index.
     *
     * @return list<array{id: ?string, name: string, arguments: string}>
     */
    public function toolCalls(): array
    {
        ksort($this->toolCalls);

        return array_values(array_filter($this->toolCalls, fn (array $call) => $call['name'] !== ''));
    }

    private function absorbToolCalls(mixed $calls): void
    {
        if (! is_array($calls)) {
            return;
        }
        foreach ($calls as $position => $call) {
            if (! is_array($call)) {
                continue;
            }
            $index = is_int($call['index'] ?? null) ? $call['index'] : (int) $position;
            $current = $this->toolCalls[$index] ?? ['id' => null, 'name' => '', 'arguments' => ''];
            if (is_string($call['id'] ?? null) && $call['id'] !== '') {
                $current['id'] = $call['id'];
            }
            $function = is_array($call['function'] ?? null) ? $call['function'] : [];
            if (is_string($function['name'] ?? null)) {
                $current['name'] .= $function['name'];
            }
            if (is_string($function['arguments'] ?? null)) {
                $current['arguments'] .= $function['arguments'];
            } elseif (is_array($function['arguments'] ?? null)) {
                $current['arguments'] .= (string) json_encode($function['arguments']);
            }
            $this->toolCalls[$index] = $current;
        }
    }

    /**
     * @param  array<string, mixed>  $chunk
     */
    private function absorbMetadata(array $chunk): void
    {
        if (is_string($chunk['model'] ?? null) && $chunk['model'] !== '') {
            $this->model = $chunk['model'];
        }

        $usage = $chunk['usage'] ?? null;
        if (is_array($usage)) {
            $this->promptTokens = is_int($usage['prompt_tokens'] ?? null) ? $usage['prompt_tokens'] : null;
            $this->completionTokens = is_int($usage['completion_tokens'] ?? null) ? $usage['completion_tokens'] : null;
        }
    }
}

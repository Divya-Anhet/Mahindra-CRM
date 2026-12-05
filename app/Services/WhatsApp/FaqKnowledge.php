<?php

namespace App\Services\WhatsApp;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemException;

class FaqKnowledge
{
    private const FILE = 'udo-faq.json';

    /**
     * Return a reference to the best approved entry, or an empty match for a question we cannot answer.
     */
    public function match(string $question): ?array
    {
        $question = trim($question);
        if (mb_strlen($question) > 500
            || ! preg_match('/\?|^(?:what|which|where|when|who|why|how|can|could|do|does|is|are|will|should|tell me)\b/i', $question)) {
            return null;
        }

        $knowledge = $this->load();
        $queryTerms = $this->terms($question);
        $best = null;
        $bestScore = 0;
        $ambiguous = false;

        foreach ($knowledge['entries'] ?? [] as $entry) {
            foreach ($entry['questions'] as $index => $approvedQuestion) {
                $terms = $this->terms($approvedQuestion);
                $overlap = count(array_intersect($terms, $queryTerms));

                if ($overlap < min(2, count($terms)) || $overlap === 0 || $overlap * 3 < count($terms) * 2) {
                    continue;
                }

                $score = (int) round(100 * $overlap / count($terms)) + $overlap;
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $best = ['id' => $entry['id'], 'question_index' => $index];
                    $ambiguous = false;
                } elseif ($score === $bestScore && $best['id'] !== $entry['id']) {
                    $ambiguous = true;
                }
            }
        }

        if ($best === null || $ambiguous) {
            return [];
        }

        return $best + ['version' => $knowledge['version'], 'fingerprint' => $knowledge['fingerprint']];
    }

    /**
     * Resolve the same approved revision that was used when the reply was queued.
     */
    public function resolve(array $match): ?array
    {
        if ($match === []) {
            return null;
        }

        $knowledge = $this->load();
        if ($knowledge === null || $knowledge['version'] !== ($match['version'] ?? null)
            || $knowledge['fingerprint'] !== ($match['fingerprint'] ?? null)) {
            return null;
        }

        foreach ($knowledge['entries'] as $entry) {
            if ($entry['id'] === ($match['id'] ?? null)) {
                return [
                    'question' => $entry['questions'][$match['question_index'] ?? 0] ?? $entry['questions'][0],
                    'passages' => $entry['passages'],
                ];
            }
        }

        return null;
    }

    private function load(): ?array
    {
        $disk = Storage::disk('local');
        try {
            if (! $disk->exists(self::FILE) || $disk->size(self::FILE) > 131072) {
                return null;
            }
            $contents = $disk->get(self::FILE);
        } catch (FilesystemException) {
            return null;
        }

        $data = is_string($contents) ? json_decode($contents, true) : null;
        if (! is_array($data) || Validator::make($data, [
            'version' => ['required', 'string', 'max:64'],
            'entries' => ['required', 'array', 'list', 'max:100'],
            'entries.*.id' => ['required', 'string', 'regex:/\A[a-z0-9_]+\z/', 'max:64', 'distinct'],
            'entries.*.source' => ['required', 'string', 'max:160'],
            'entries.*.questions' => ['required', 'array', 'list', 'max:12'],
            'entries.*.questions.*' => ['required', 'string', 'max:160'],
            'entries.*.passages' => ['required', 'array', 'list', 'max:8'],
            'entries.*.passages.*' => ['required', 'string', 'max:420'],
        ])->fails()) {
            return null;
        }

        $data['fingerprint'] = hash('sha256', $contents);

        return $data;
    }

    /** @return list<string> */
    private function terms(string $text): array
    {
        $terms = str_word_count(strtolower(Str::ascii($text)), 1);
        $terms = array_diff($terms, [
            'a', 'an', 'and', 'are', 'at', 'can', 'could', 'do', 'does', 'for', 'from', 'how', 'i',
            'in', 'is', 'it', 'me', 'my', 'of', 'on', 'or', 'please', 'should', 'tell', 'the', 'to',
            'udo', 'mahindra', 'what', 'when', 'which', 'where', 'who', 'why', 'will', 'with', 'you',
        ]);

        return array_values(array_unique(array_map(fn (string $term): string => Str::singular($term), $terms)));
    }
}

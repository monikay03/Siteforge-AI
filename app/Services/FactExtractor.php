<?php

namespace App\Services;

use App\Models\BusinessFact;
use App\Models\Evidence;
use App\Models\Project;

class FactExtractor
{
    public function extract(Project $project): int
    {
        $created = 0;
        $evidenceItems = $project->evidence()->whereIn('status', ['ready', 'confirmed'])->get();

        foreach ($evidenceItems as $evidence) {
            $candidates = $evidence->kind === 'owner_input'
                ? $this->ownerCandidates($evidence)
                : $this->textCandidates($evidence);

            foreach ($candidates as [$key, $value, $excerpt]) {
                if ($this->store($project, $evidence, $key, $value, $excerpt)) {
                    $created++;
                }
            }
        }

        return $created;
    }

    private function ownerCandidates(Evidence $evidence): array
    {
        $key = $evidence->metadata['fact_key'] ?? null;
        $value = trim((string) $evidence->content);
        $allowed = ['business_name', 'city', 'phone', 'email', 'address'];

        return $value !== '' && in_array($key, $allowed, true) ? [[$key, $value, $value]] : [];
    }

    private function textCandidates(Evidence $evidence): array
    {
        if (in_array($evidence->kind, ['search_result', 'search_status'], true)) {
            return [];
        }
        $text = (string) $evidence->content;
        if (trim($text) === '') {
            return [];
        }

        $candidates = [];
        $this->appendMatches($candidates, $text, 'email', '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/iu');
        $this->appendMatches($candidates, $text, 'phone', '/(?:\bphone\b|\btel\b|\bcall\b|\bmobile\b|\bcontact(?:\s+us)?\b|\bwhats?app\b)\s*[:\-]?\s*(\+?\d[\d\s().-]{6,}\d)/iu', 1);
        $this->appendMatches($candidates, $text, 'address', '/(?:^|\n)\s*(?:address|location)\s*[:\-]\s*([^\r\n]{6,180})/imu', 1);
        $this->appendMatches($candidates, $text, 'opening_hours', '/(?:^|\n)\s*(?:(?:business|opening)\s+)?hours?\s*[:\-]\s*([^\r\n]{4,180})/imu', 1);
        $this->appendPriceMatches($candidates, $text);

        return $candidates;
    }

    private function appendMatches(array &$candidates, string $text, string $key, string $pattern, int $group = 0): void
    {
        if (!preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE)) {
            return;
        }

        foreach ($matches[$group] as [$value, $offset]) {
            $value = trim($value, " \t\n\r\0\x0B.,;|");
            if ($key === 'phone') {
                $digits = preg_replace('/\D+/', '', $value);
                if (strlen($digits) < 8 || strlen($digits) > 15) {
                    continue;
                }
            }
            if ($value === '') {
                continue;
            }

            $start = max(0, $offset - 90);
            $excerpt = trim(mb_substr($text, $start, min(240, mb_strlen($text) - $start)));
            $candidates[] = [$key, mb_substr($value, 0, 255), $excerpt];
        }
    }

    private function appendPriceMatches(array &$candidates, string $text): void
    {
        $patterns = [
            '/(?:₹|\bINR\b|\bRs\.?\s*|\bUSD\b|\$)\s?\d[\d,]*(?:\.\d{1,2})?/iu',
            '/(?<!\w)\d[\d,]*(?:\.\d{1,2})?\s?(?:INR|Rs\.?|rupees?|USD|dollars?)(?!\w)/iu',
        ];

        $all = [];
        foreach ($patterns as $pattern) {
            if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE)) {
                array_push($all, ...$matches[0]);
            }
        }
        usort($all, fn ($left, $right) => $left[1] <=> $right[1]);

        $lastEnd = -1;
        foreach ($all as [$value, $offset]) {
            if ($offset < $lastEnd) {
                continue;
            }
            $lastEnd = $offset + strlen($value);
            $start = strrpos(substr($text, 0, $offset), "\n");
            $start = $start === false ? 0 : $start + 1;
            $end = strpos($text, "\n", $offset);
            $line = trim(substr($text, $start, ($end === false ? strlen($text) : $end) - $start));
            $positionInLine = max(0, $offset - $start);
            $context = substr($line, 0, $positionInLine).' '.substr($line, $positionInLine + strlen($value));
            $context = preg_replace('/\b(price|cost|fee|charge|starting|from|at|per)\b\s*[:\-]?/iu', '', $context);
            $context = trim(preg_replace('/[^\pL\pN]+/u', ' ', $context));
            $suffix = $context !== '' ? ':'.substr(hash('sha256', mb_strtolower($context)), 0, 16) : '';
            $excerpt = trim(mb_substr($text, max(0, $offset - 90), 240));
            $candidates[] = ['price'.$suffix, mb_substr(trim($value), 0, 255), $excerpt];
        }
    }

    private function store(Project $project, Evidence $evidence, string $key, string $value, string $excerpt): bool
    {
        $normalized = $this->normalize($key, $value);
        if ($normalized === '') {
            return false;
        }

        $hash = hash('sha256', $normalized);
        $confirmedMatch = $project->businessFacts()
            ->where('fact_key', $key)->where('value_hash', $hash)->where('status', 'confirmed')->exists();
        $fact = BusinessFact::firstOrCreate(
            ['evidence_id' => $evidence->id, 'fact_key' => $key, 'value_hash' => $hash],
            [
                'project_id' => $project->id,
                'value' => mb_substr($value, 0, 1000),
                'excerpt' => mb_substr($excerpt, 0, 1000),
                'status' => ($evidence->kind === 'owner_input' || $confirmedMatch) ? 'confirmed' : 'needs_review',
            ]
        );

        $shouldCheckConflicts = $fact->wasRecentlyCreated;
        if (!$fact->wasRecentlyCreated && $fact->status === 'superseded') {
            $fact->update(['status' => ($evidence->kind === 'owner_input' || $confirmedMatch) ? 'confirmed' : 'needs_review']);
            $shouldCheckConflicts = true;
        }

        if (!$shouldCheckConflicts) {
            return false;
        }

        $different = $project->businessFacts()->where('fact_key', $key)
            ->where('value_hash', '!=', $hash)->whereIn('status', ['needs_review', 'confirmed', 'conflict'])->exists();
        if ($different) {
            $group = hash('sha256', $project->id.'|'.$key);
            $project->businessFacts()->where('fact_key', $key)->whereIn('status', ['needs_review', 'confirmed', 'conflict'])
                ->update(['status' => 'conflict', 'conflict_group' => $group]);
            $fact->update(['status' => 'conflict', 'conflict_group' => $group]);
        }

        return true;
    }

    private function normalize(string $key, string $value): string
    {
        if ($key === 'email') {
            return mb_strtolower(trim($value));
        }
        if ($key === 'phone') {
            return preg_replace('/\D+/', '', $value);
        }
        if (str_starts_with($key, 'price')) {
            $currency = preg_match('/₹|\bINR\b|\bRs\.?|\brupees?\b/iu', $value) ? 'inr' : (preg_match('/\$|\bUSD\b|\bdollars?\b/iu', $value) ? 'usd' : 'unknown');
            $amount = preg_replace('/[^\d.]/', '', str_replace(',', '', $value));
            return $currency.':'.$amount;
        }

        return mb_strtolower(preg_replace('/\s+/', ' ', trim($value)));
    }
}

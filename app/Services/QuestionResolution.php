<?php

namespace App\Services;

use App\Models\Project;
use Illuminate\Support\Str;

class QuestionResolution
{
    private const QUESTION_TYPES = [
        'business_services', 'design_styles', 'business_description', 'contact_email', 'contact_phone',
        'business_address', 'source_fact_review', 'rejected_source', 'source_access', 'gallery_images',
        'service_prices', 'testimonials', 'website_content', 'other',
    ];

    private const DESTINATIONS = [
        'business_services' => ['Business workspace', 'Services Offered', 'services-editor', 'Service names, descriptions, and optional confirmed prices', 'Add the services this business actually offers.'],
        'design_styles' => ['Business details', 'Design Styles', 'design-styles', 'Design styles', 'Describe the styles this business offers.'],
        'business_description' => ['Business details', 'Business Description', 'business-description', 'Business description', 'Add a short, owner-written description of the business.'],
        'contact_email' => ['Business details', 'Contact Information', 'contact-email', 'Business email', 'Enter a verified email customers can use.'],
        'contact_phone' => ['Business details', 'Contact Information', 'contact-phone', 'Business phone', 'Enter a verified phone number customers can use.'],
        'business_address' => ['Business details', 'Location', 'business-address', 'Business address', 'Enter the address only if the business wants to publish it.'],
        'source_fact_review' => ['Documents & Sources', 'Extracted Information Review', 'extracted-facts', 'Sourced fact review', 'Compare the value with its source, then confirm or reject it.'],
        'rejected_source' => ['Documents & Sources', 'Rejected Facts / Source Review', 'extracted-facts', 'Rejected source review', 'Review the original source. If the rejected detail was the only relevant item, mark the source as reviewed.'],
        'source_access' => ['Documents & Sources', 'Sources and web research', 'sources-research', 'Blocked or unreadable source', 'This site could not be read. Add the relevant details yourself or upload a readable file.'],
        'gallery_images' => ['Project Editor', 'Gallery', 'gallery-editor', 'Business photos', 'Upload photos the business owns and wants to publish.'],
        'service_prices' => ['Project Editor', 'Services Offered', 'services-editor', 'Service prices', 'Add a price only when the business has confirmed it.'],
        'testimonials' => ['Project Editor', 'Testimonials', 'custom-sections-editor', 'Testimonials', 'Add only real testimonials that are approved for publication.'],
        'website_content' => ['Project Editor', 'Website Section', 'website-draft', 'Website content', 'Add the missing detail to the relevant website section.'],
        'other' => ['Business details', 'Business Description', 'business-description', 'Business description', 'Add this missing business detail in your own words.'],
    ];

    public function build(Project $project, array $incomingDetails = [], array $legacyQuestions = []): array
    {
        $site = is_array($project->site_data) ? $project->site_data : [];
        $stored = is_array($project->open_questions) ? $project->open_questions : [];
        $questions = [];

        foreach ($stored as $record) {
            if (is_array($record) && isset($record['id'], $record['type'])) {
                $this->merge($questions, $record);
            } elseif (is_string($record) && trim($record) !== '') {
                $this->merge($questions, $this->fromLegacy($record));
            }
        }

        foreach ($incomingDetails ?: (is_array($site['question_details'] ?? null) ? $site['question_details'] : []) as $detail) {
            if (!is_array($detail)) continue;
            $type = in_array($detail['type'] ?? '', self::QUESTION_TYPES, true) ? $detail['type'] : 'other';
            $title = (string) ($detail['title'] ?? '');
            $focus = (string) ($detail['fact_key'] ?? '');
            if ($focus === '') $focus = $this->focusFromText($title);
            $this->merge($questions, $this->make($type, $title, (string) ($detail['reason'] ?? ''), (array) ($detail['source_ids'] ?? []), $focus));
        }

        foreach ($legacyQuestions ?: (is_array($site['questions'] ?? null) ? $site['questions'] : []) as $legacy) {
            if (is_string($legacy) && trim($legacy) !== '') $this->merge($questions, $this->fromLegacy($legacy));
        }

        $this->mergeReviewFacts($questions, $project);

        if (is_array($project->site_data) && empty($site['services'])) {
            $category = (string) $project->business_category;
            $title = in_array($category, ['beauty', 'restaurant', 'retail'], true)
                ? 'Which services or offerings does this business provide?'
                : 'Which services does this business offer?';
            $this->merge($questions, $this->make('business_services', $title, 'A website draft is ready, but no service list has been saved for this project.'));
        }

        if (is_array($project->site_data) && $project->business_category === 'beauty' && !filled($project->design_styles)) {
            $this->merge($questions, $this->make('design_styles', 'What design styles does this business offer?', 'The business category is beauty, but no design styles have been provided.'));
        }

        $blockedSources = $project->evidence()->whereIn('status', ['blocked', 'needs_text'])->whereIn('kind', ['link', 'upload'])->get();
        if ($blockedSources->isNotEmpty()) {
            $item = $this->make('source_access', 'Review sources that could not be read', 'Some links or files did not expose readable text. Add the relevant details in Business Information or upload a readable copy.');
            $item['evidence_ids'] = $blockedSources->pluck('id')->values()->all();
            $this->merge($questions, $item);
        }

        $evidence = $project->relationLoaded('evidence') ? $project->evidence : $project->evidence()->get();
        $facts = $project->relationLoaded('businessFacts') ? $project->businessFacts : $project->businessFacts()->with('evidence')->get();
        $byId = collect($questions)->keyBy('id')->all();

        foreach ($byId as &$question) {
            $destination = self::DESTINATIONS[$question['type']] ?? self::DESTINATIONS['other'];
            $question['destination'] = [
                'page' => $destination[0], 'section' => $destination[1], 'anchor' => $destination[2],
                'field' => $destination[3], 'action' => $destination[4],
            ];
            $question['status'] = $this->status($question, $project, $facts);
            $question['sources'] = $this->sourceReferences($question, $evidence, $facts);
            $question['can_decide_source'] = in_array($question['type'], ['rejected_source', 'source_access'], true);
        }
        unset($question);

        return collect($byId)->sortBy(fn ($question) => [
            $question['status'] === 'resolved' ? 2 : ($question['status'] === 'in_progress' ? 1 : 0),
            $question['title'],
        ])->values()->all();
    }

    public function start(Project $project, string $questionId): ?array
    {
        $questions = $this->build($project);
        $target = null;
        foreach ($questions as &$question) {
            if ($question['id'] === $questionId) {
                $question['workflow_status'] = 'in_progress';
                $target = $question;
            }
        }
        unset($question);
        if (!$target) return null;
        $project->open_questions = $questions;
        $project->save();

        return $target;
    }

    public function decideSourceReviewed(Project $project, string $questionId): ?array
    {
        return $this->confirmResolved($project, $questionId);
    }

    public function confirmResolved(Project $project, string $questionId): ?array
    {
        $questions = $this->build($project);
        $found = false;
        foreach ($questions as &$question) {
            if ($question['id'] === $questionId && $question['status'] !== 'resolved') {
                $question['decision'] = 'owner_confirmed_resolution';
                $question['workflow_status'] = 'resolved';
                $question['resolved_fingerprint'] = $this->completionFingerprint($question, $project);
                $found = true;
            }
        }
        unset($question);
        if (!$found) return null;
        $project->open_questions = $questions;
        $project->save();

        return collect($questions)->firstWhere('id', $questionId);
    }

    private function mergeReviewFacts(array &$questions, Project $project): void
    {
        $facts = $project->relationLoaded('businessFacts') ? $project->businessFacts : $project->businessFacts()->with('evidence')->get();
        $unresolved = $facts->whereIn('status', ['needs_review', 'conflict']);
        foreach ($unresolved->groupBy(fn ($fact) => explode(':', $fact->fact_key)[0]) as $key => $group) {
            $label = ucwords(str_replace('_', ' ', $key));
            $item = $this->make('source_fact_review', 'Review sourced '.$label.' information', 'A document, link, or search result contains this value. It will not be used as confirmed business information until you review it.', [], $key);
            $item['fact_ids'] = $group->pluck('id')->values()->all();
            $this->merge($questions, $item);
            $index = array_search($item['id'], array_column($questions, 'id'), true);
            if ($index !== false) {
                $questions[$index]['fact_ids'] = array_values(array_unique(array_merge($questions[$index]['fact_ids'] ?? [], $item['fact_ids'])));
            }
        }

        $rejectedSources = $facts->where('status', 'rejected')->pluck('evidence_id')->unique()->values()->all();
        if ($rejectedSources) {
            $item = $this->make('rejected_source', 'Review source text that was left out', 'You rejected at least one fact from a source. The source may contain other details that the generator also left out. Review it or decide it is not needed.');
            $item['evidence_ids'] = $rejectedSources;
            $this->merge($questions, $item);
            $index = array_search($item['id'], array_column($questions, 'id'), true);
            if ($index !== false) {
                $questions[$index]['evidence_ids'] = array_values(array_unique(array_merge($questions[$index]['evidence_ids'] ?? [], $rejectedSources)));
            }
        }
    }

    private function fromLegacy(string $text): array
    {
        $lower = mb_strtolower($text);
        if (str_contains($lower, 'reject') || str_contains($lower, 'left out because')) return $this->make('rejected_source', $text, 'A rejected fact may cause related text from that source to be excluded too.');
        if (preg_match('/block|cannot access|unreadable|could not be read|social site/', $lower)) {
            return $this->make('source_access', $text, 'The source could not be read. Add the relevant information yourself or upload a readable file.');
        }
        if (str_contains($lower, 'sourced') || str_contains($lower, 'conflict') || str_contains($lower, 'review the') && preg_match('/email|phone|address|price|hours?/', $lower)) {
            $focus = preg_match('/email|phone|address|price|hours?/', $lower, $match) ? $match[0] : '';
            return $this->make('source_fact_review', $text, 'This value came from a source and needs your review before it can be used.', [], $focus);
        }
        if (preg_match('/service|offering|mehendi|mehndi|salon/', $lower)) return $this->make('business_services', $text, 'The website needs a service list supplied or approved by the business owner.');
        if (preg_match('/design|style|arabic|bridal|floral|mandala/', $lower)) return $this->make('design_styles', $text, 'Design styles need to come from the business owner.');
        if (preg_match('/gallery|photo|image/', $lower)) return $this->make('gallery_images', $text, 'No owner-provided images are available for this request.');
        if (preg_match('/testimonial|review|quote/', $lower)) return $this->make('testimonials', $text, 'Testimonials must be genuine and approved for publication.');
        if (preg_match('/price|cost|fee/', $lower)) return $this->make('service_prices', $text, 'No confirmed price is available for this request.');
        if (preg_match('/description|about the business/', $lower)) return $this->make('business_description', $text, 'The business description needs owner-provided detail.');
        if (preg_match('/email/', $lower)) return $this->make('contact_email', $text, 'Add an email only if it is verified and the business wants to publish it.');
        if (preg_match('/phone|call/', $lower)) return $this->make('contact_phone', $text, 'Add a phone number only if it is verified and the business wants to publish it.');
        if (preg_match('/address|location/', $lower)) return $this->make('business_address', $text, 'Add an address only if it is verified and the business wants to publish it.');

        return $this->make('website_content', $text, 'The website is missing a detail that should come from the business owner.');
    }

    private function make(string $type, string $title, string $reason, array $sourceIds = [], string $focus = ''): array
    {
        $type = in_array($type, self::QUESTION_TYPES, true) ? $type : 'other';
        $title = trim($title) !== '' ? trim($title) : 'Add missing business information';
        $identity = in_array($type, ['business_services', 'design_styles', 'business_description', 'contact_email', 'contact_phone', 'business_address', 'rejected_source', 'source_access', 'gallery_images', 'service_prices', 'testimonials', 'website_content'], true)
            ? $type
            : $type.'-'.Str::slug($focus ?: $title);
        if ($type === 'source_fact_review') $identity = $type.'-'.Str::slug($focus ?: 'business-fact');

        return [
            'id' => 'q-'.$identity, 'type' => $type, 'focus' => $focus,
            'title' => $title,
            'reason' => trim($reason) !== '' ? trim($reason) : 'This detail needs your attention before it can be used on the website.',
            'source_ids' => array_values(array_unique(array_filter($sourceIds, 'is_string'))),
            'fact_ids' => [], 'evidence_ids' => [],
        ];
    }

    private function merge(array &$questions, array $incoming): void
    {
        $index = array_search($incoming['id'], array_column($questions, 'id'), true);
        if ($index === false) {
            $questions[] = $incoming;
            return;
        }
        $storedFactIds = $questions[$index]['fact_ids'] ?? [];
        $storedEvidenceIds = $questions[$index]['evidence_ids'] ?? [];
        if (($questions[$index]['status'] ?? null) === 'resolved'
            && (array_diff($incoming['fact_ids'] ?? [], $storedFactIds) || array_diff($incoming['evidence_ids'] ?? [], $storedEvidenceIds))) {
            unset($questions[$index]['decision'], $questions[$index]['workflow_status'], $questions[$index]['resolved_fingerprint']);
        }
        foreach (['source_ids', 'fact_ids', 'evidence_ids'] as $key) {
            $questions[$index][$key] = array_values(array_unique(array_merge($questions[$index][$key] ?? [], $incoming[$key] ?? [])));
        }
        if (trim($questions[$index]['reason'] ?? '') === '' && !empty($incoming['reason'])) $questions[$index]['reason'] = $incoming['reason'];
    }

    private function status(array $question, Project $project, $facts): string
    {
        if (in_array($question['decision'] ?? null, ['owner_reviewed', 'owner_confirmed_resolution'], true)
            && (!isset($question['resolved_fingerprint']) || hash_equals((string) $question['resolved_fingerprint'], $this->completionFingerprint($question, $project)))) return 'resolved';
        if (($question['workflow_status'] ?? null) === 'resolved' && !isset($question['decision']) && !isset($question['resolved_fingerprint'])) return 'resolved';
        $site = $project->site_data ?? [];
        $type = $question['type'];

        $resolved = match ($type) {
            'business_services' => count($site['services'] ?? []) > 0,
            'design_styles' => filled($project->design_styles),
            'business_description' => filled($project->business_description),
            'contact_email' => filled($project->email),
            'contact_phone' => filled($project->phone),
            'business_address' => filled($project->address),
            'source_fact_review' => $this->factsResolved($question, $facts),
            'rejected_source' => false,
            'source_access' => !$project->evidence()->whereIn('id', $question['evidence_ids'] ?? [])->whereIn('status', ['blocked', 'needs_text'])->exists(),
            'gallery_images' => $project->evidence()->where('kind', 'upload')->where('status', 'image_saved')->exists(),
            'service_prices' => !empty($site['verified_prices']) || collect($site['services'] ?? [])->contains(fn ($service) => is_array($service) && filled($service['price'] ?? null)),
            'testimonials' => collect($site['custom_sections'] ?? [])->contains(fn ($section) => ($section['type'] ?? '') === 'testimonials' && ($section['owner_confirmed'] ?? false) && filled($section['content'] ?? null)),
            'website_content' => filled($site['about'] ?? null) || filled($site['hero_description'] ?? null),
            default => false,
        };

        if ($resolved) return 'resolved';
        return ($question['workflow_status'] ?? null) === 'in_progress' ? 'in_progress' : 'pending';
    }

    private function completionFingerprint(array $question, Project $project): string
    {
        $site = is_array($project->site_data) ? $project->site_data : [];
        $payload = match ($question['type']) {
            'business_services' => $site['services'] ?? [],
            'design_styles' => $project->design_styles,
            'business_description' => $project->business_description,
            'contact_email' => $project->email,
            'contact_phone' => $project->phone,
            'business_address' => $project->address,
            'source_fact_review' => $project->businessFacts()->whereIn('id', $question['fact_ids'] ?? [])->get(['id', 'status', 'value_hash'])->toArray(),
            'rejected_source', 'source_access' => $project->evidence()->whereIn('id', $question['evidence_ids'] ?? [])->get(['id', 'status', 'updated_at'])->toArray(),
            'gallery_images' => $project->evidence()->where('kind', 'upload')->where('status', 'image_saved')->pluck('id')->all(),
            'service_prices' => [$site['verified_prices'] ?? [], collect($site['services'] ?? [])->pluck('price')->all()],
            'testimonials' => collect($site['custom_sections'] ?? [])->where('type', 'testimonials')->values()->all(),
            'website_content' => [$site['about'] ?? null, $site['hero_description'] ?? null],
            default => [$project->business_description, $site['about'] ?? null],
        };

        return hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private function focusFromText(string $text): string
    {
        $lower = mb_strtolower($text);
        foreach (['email', 'phone', 'address', 'opening_hours', 'price'] as $field) {
            if (str_contains($lower, str_replace('_', ' ', $field))) return $field;
        }
        return '';
    }

    private function factsResolved(array $question, $facts): bool
    {
        $items = collect($question['fact_ids'] ?? [])->isNotEmpty()
            ? $facts->whereIn('id', $question['fact_ids'])
            : $facts->filter(fn ($fact) => explode(':', $fact->fact_key)[0] === ($question['focus'] ?? ''));

        return $items->isNotEmpty() && $items->every(fn ($fact) => in_array($fact->status, ['confirmed', 'rejected', 'superseded'], true));
    }

    private function sourceReferences(array $question, $evidence, $facts): array
    {
        $ids = collect($question['evidence_ids'] ?? []);
        foreach ($question['source_ids'] ?? [] as $sourceId) {
            if (preg_match('/^(?:owner|source)-(\d+)$/', $sourceId, $match)) $ids->push((int) $match[1]);
            if (preg_match('/^fact-(\d+)$/', $sourceId, $match)) {
                $fact = $facts->firstWhere('id', (int) $match[1]);
                if ($fact) $ids->push($fact->evidence_id);
            }
        }
        foreach ($question['fact_ids'] ?? [] as $factId) {
            $fact = $facts->firstWhere('id', (int) $factId);
            if ($fact) $ids->push($fact->evidence_id);
        }
        $items = $evidence->whereIn('id', $ids->unique()->values());
        if ($question['type'] === 'source_fact_review' && $items->isEmpty()) {
            $items = $facts->whereIn('id', $question['fact_ids'] ?? [])->pluck('evidence')->filter();
        }

        return $items->unique('id')->map(fn ($item) => [
            'label' => $item->label,
            'url' => $item->url,
            'anchor' => $item->kind === 'upload' ? 'file-evidence-'.$item->id : 'source-evidence-'.$item->id,
            'excerpt' => $item->content ? Str::limit($item->content, 240) : null,
        ])->values()->all();
    }
}

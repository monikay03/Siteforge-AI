<?php

namespace App\Http\Controllers;

use App\Models\Project;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class CustomSectionController
{
    private const TYPES = 'testimonials,gallery,portfolio,pricing,faq,team,features,statistics,cta,custom';

    public function store(Request $request, Project $project)
    {
        $this->authorizeProject($request, $project);
        abort_unless(is_array($project->site_data), 422, 'Generate a website draft before adding sections.');
        $data = $request->validate([
            'title' => 'required|string|max:120', 'type' => 'required|in:'.self::TYPES,
            'content' => 'nullable|string|max:5000',
        ]);
        if ($data['type'] === 'testimonials' && !$request->boolean('testimonial_confirmed')) {
            return back()->withErrors(['testimonial_confirmed' => 'Confirm that the testimonials are genuine and approved for publication.'])->withInput();
        }
        $site = $project->site_data;
        if (count($site['custom_sections'] ?? []) >= 20) {
            return back()->withErrors(['section' => 'A website can have up to 20 custom sections.']);
        }
        $this->saveRevision($project, 'custom_section_add', $data['type']);
        $site['sections_enabled'] ??= ['about', 'services', 'why_choose_us', 'gallery', 'verified_prices', 'contact'];
        $site['sections_order'] ??= ['about', 'services', 'why_choose_us', 'gallery', 'verified_prices', 'contact'];
        $site['custom_sections'] ??= [];
        $site['custom_sections'][] = [
            'id' => (string) Str::uuid(), 'title' => trim($data['title']), 'type' => $data['type'],
            'content' => trim($data['content'] ?? ''), 'visible' => true,
            'owner_confirmed' => $data['type'] === 'testimonials',
            'order' => count($site['sections_order'] ?? []) + count($site['custom_sections']),
        ];
        $lastId = $site['custom_sections'][array_key_last($site['custom_sections'])]['id'];
        $customKey = 'custom-'.$lastId;
        $site['sections_enabled'] = array_values(array_unique(array_merge($site['sections_enabled'], [$customKey])));
        $site['sections_order'][] = $customKey;
        $project->site_data = $site;
        $project->save();

        return back()->with('notice', 'Custom section added. Its content is marked as owner-provided.');
    }

    public function update(Request $request, Project $project, string $sectionId)
    {
        $this->authorizeProject($request, $project);
        $data = $request->validate([
            'title' => 'required|string|max:120', 'type' => 'required|in:'.self::TYPES,
            'content' => 'nullable|string|max:5000', 'visible' => 'nullable|boolean',
        ]);
        if ($data['type'] === 'testimonials' && !$request->boolean('testimonial_confirmed')) {
            return back()->withErrors(['testimonial_confirmed' => 'Confirm that the testimonials are genuine and approved for publication.'])->withInput();
        }
        $site = $project->site_data ?? [];
        $index = $this->sectionIndex($site, $sectionId);
        abort_if($index === null, 404);
        $this->saveRevision($project, 'custom_section_edit', $sectionId);
        $site['custom_sections'][$index] = array_merge($site['custom_sections'][$index], [
            'title' => trim($data['title']), 'type' => $data['type'], 'content' => trim($data['content'] ?? ''),
            'visible' => (bool) ($data['visible'] ?? false),
            'owner_confirmed' => $data['type'] === 'testimonials',
        ]);
        $key = 'custom-'.$sectionId;
        $enabled = $site['sections_enabled'] ?? ['about', 'services', 'why_choose_us', 'gallery', 'verified_prices', 'contact'];
        $site['sections_enabled'] = $site['custom_sections'][$index]['visible']
            ? array_values(array_unique(array_merge($enabled, [$key])))
            : array_values(array_diff($enabled, [$key]));
        $project->site_data = $site;
        $project->save();

        return back()->with('notice', 'Custom section saved.');
    }

    public function duplicate(Request $request, Project $project, string $sectionId)
    {
        $this->authorizeProject($request, $project);
        $site = $project->site_data ?? [];
        $index = $this->sectionIndex($site, $sectionId);
        abort_if($index === null, 404);
        if (count($site['custom_sections'] ?? []) >= 20) {
            return back()->withErrors(['section' => 'A website can have up to 20 custom sections.']);
        }
        $this->saveRevision($project, 'custom_section_duplicate', $sectionId);
        $copy = $site['custom_sections'][$index];
        $copy['id'] = (string) Str::uuid();
        $copy['title'] = mb_substr($copy['title'].' (copy)', 0, 120);
        $copy['order'] = count($site['sections_order'] ?? []) + count($site['custom_sections']);
        $site['custom_sections'][] = $copy;
        $site['sections_order'] ??= ['about', 'services', 'why_choose_us', 'gallery', 'verified_prices', 'contact'];
        $site['sections_order'][] = 'custom-'.$copy['id'];
        if ($copy['visible'] ?? true) {
            $site['sections_enabled'] = array_values(array_unique(array_merge($site['sections_enabled'] ?? ['about', 'services', 'why_choose_us', 'gallery', 'verified_prices', 'contact'], ['custom-'.$copy['id']])));
        }
        $project->site_data = $site;
        $project->save();

        return back()->with('notice', 'Section duplicated. Edit its content before publishing.');
    }

    public function destroy(Request $request, Project $project, string $sectionId)
    {
        $this->authorizeProject($request, $project);
        $site = $project->site_data ?? [];
        $index = $this->sectionIndex($site, $sectionId);
        abort_if($index === null, 404);
        $this->saveRevision($project, 'custom_section_delete', $sectionId);
        array_splice($site['custom_sections'], $index, 1);
        $key = 'custom-'.$sectionId;
        $site['sections_enabled'] = array_values(array_diff($site['sections_enabled'] ?? [], [$key]));
        $site['sections_order'] = array_values(array_diff($site['sections_order'] ?? [], [$key]));
        $project->site_data = $site;
        $project->save();

        return back()->with('notice', 'Custom section deleted.');
    }

    private function authorizeProject(Request $request, Project $project): void
    {
        abort_unless((int) $project->user_id === (int) $request->user()->id, 404);
    }

    private function sectionIndex(array $site, string $id): ?int
    {
        foreach ($site['custom_sections'] ?? [] as $index => $section) {
            if (($section['id'] ?? null) === $id) return $index;
        }

        return null;
    }

    private function saveRevision(Project $project, string $action, string $section): void
    {
        $project->revisions()->create([
            'action' => $action, 'section' => $section, 'site_data' => $project->site_data ?? [],
            'open_questions' => $project->open_questions ?? [],
        ]);
    }
}

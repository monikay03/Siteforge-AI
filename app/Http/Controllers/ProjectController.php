<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\BusinessFact;
use App\Models\Evidence;
use App\Models\ProjectRevision;
use App\Services\FactExtractor;
use App\Services\DocumentTextExtractor;
use App\Services\SourceReader;
use App\Services\SiteWriter;
use App\Services\QuestionResolution;
use App\Services\StockImageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ProjectController
{
    public function dashboard(Request $request)
    {
        $projects = $request->user()->projects()->withCount([
            'evidence',
            'inquiries as unread_inquiries_count' => fn ($query) => $query->whereNull('read_at'),
        ])->latest()->get();
        $stats = [
            'total' => $projects->count(),
            'published' => $projects->where('status', 'published')->count(),
            'drafts' => $projects->where('status', 'draft')->count(),
            'unread_inquiries' => $projects->sum('unread_inquiries_count'),
        ];

        return view('dashboard', compact('projects', 'stats'));
    }

    public function create()
    {
        return view('project-create');
    }

    public function store(Request $request, DocumentTextExtractor $documents)
    {
        $data = $request->validate([
            'business_name' => 'required|string|max:160',
            'business_category' => 'required|in:beauty,restaurant,portfolio,professional,educational,retail,local_business',
            'city' => 'nullable|string|max:120',
            'business_website' => 'nullable|url|max:2048',
            'business_listing_url' => 'nullable|url|max:2048',
            'phone' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:190',
            'address' => 'nullable|string|max:255',
            'business_description' => 'nullable|string|max:3000',
            'design_styles' => 'nullable|string|max:1200',
            'social_links' => 'nullable|array|max:8',
            'social_links.*' => 'nullable|url|max:2048',
            'files' => 'nullable|array|max:8',
            'files.*' => 'file|max:10240|mimes:pdf,docx,txt,csv,jpg,jpeg,png,webp',
        ]);

        $project = DB::transaction(function () use ($request, $data) {
            $links = collect($data['social_links'] ?? [])->filter()->all();
            $sources = array_values(array_filter(array_merge([$data['business_website'] ?? null, $data['business_listing_url'] ?? null], array_values($links))));

            $project = $request->user()->projects()->create([
                'owner_token' => hash('sha256', 'user:'.$request->user()->id),
                'business_name' => $data['business_name'],
                'business_category' => $data['business_category'],
                'city' => $data['city'] ?? null,
                'business_website' => $data['business_website'] ?? null,
                'business_listing_url' => $data['business_listing_url'] ?? null,
                'phone' => $data['phone'] ?? null,
                'email' => $data['email'] ?? null,
                'address' => $data['address'] ?? null,
                'business_description' => $data['business_description'] ?? null,
                'design_styles' => $data['design_styles'] ?? null,
                'social_links' => $links,
                'sources' => $sources,
            ]);

            $this->syncOwnerEvidence($project);

            foreach ($request->file('files', []) as $file) {
                $storedPath = $file->store('private-uploads', 'local');
                $extracted = $documents->extract($file);
                $content = $extracted['content'];
                $status = $extracted['status'];

                $project->evidence()->create([
                    'kind' => 'upload',
                    'label' => $file->getClientOriginalName(),
                    'content' => $content,
                    'status' => $status,
                    'metadata' => [
                        'mime' => $file->getMimeType(),
                        'size' => $file->getSize(),
                        'path' => $storedPath,
                    ],
                ]);
            }

            return $project;
        });

        return redirect()->route('projects.show', $project)->with('notice', 'Business profile saved. Your files are stored privately.');
    }

    public function show(Request $request, Project $project, QuestionResolution $questions)
    {
        $project = $this->owned($request, $project);
        $project->load(['evidence', 'businessFacts.evidence', 'inquiries' => fn ($query) => $query->latest()->limit(5), 'revisions' => fn ($query) => $query->latest('created_at')->limit(10)]);

        $questionList = $questions->build($project);
        if ($project->open_questions !== $questionList) {
            $project->open_questions = $questionList;
            $project->save();
        }

        return view('project', ['p' => $project, 'questions' => $questionList]);
    }

    public function preview(Request $request, Project $project, StockImageService $stockImages)
    {
        $project = $this->owned($request, $project);
        abort_unless(is_array($project->site_data), 404);
        if ($request->filled('theme')) {
            $theme = $request->validate(['theme' => 'in:luxury_editorial,modern_minimal,premium_boutique,creative_contemporary,elegant_traditional'])['theme'];
            $site = $project->site_data;
            $site['theme'] = $theme;
            $project->site_data = $site;
        }
        $this->loadGallery($project);

        return view('public', ['p' => $project, 'preview' => true, 'fallbackImages' => $stockImages->fallbackForProject($project)['images']]);
    }

    public function projectImage(Request $request, Project $project, Evidence $evidence)
    {
        $project = $this->owned($request, $project);
        abort_unless((int) $evidence->project_id === (int) $project->id, 404);

        return $this->serveBusinessImage($evidence, false);
    }

    public function projectFile(Request $request, Project $project, Evidence $evidence)
    {
        $project = $this->owned($request, $project);
        abort_unless((int) $evidence->project_id === (int) $project->id && $evidence->kind === 'upload' && $evidence->status !== 'image_saved', 404);
        $mime = strtolower((string) data_get($evidence->metadata, 'mime'));
        abort_unless(in_array($mime, [
            'application/pdf', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel',
        ], true), 404);
        $path = data_get($evidence->metadata, 'path');
        abort_unless(is_string($path) && str_starts_with($path, 'private-uploads/') && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->download($path, basename($evidence->label), ['X-Content-Type-Options' => 'nosniff']);
    }

    public function publishedImage(string $slug, Evidence $evidence)
    {
        $project = Project::where('slug', $slug)->where('status', 'published')->firstOrFail();
        abort_unless((int) $evidence->project_id === (int) $project->id, 404);

        return $this->serveBusinessImage($evidence, true);
    }

    public function uploadImages(Request $request, Project $project)
    {
        $project = $this->owned($request, $project);
        $data = $request->validate([
            'images' => 'required|array|max:8',
            'images.*' => 'required|image|mimes:jpg,jpeg,png,webp|max:10240',
        ]);
        $this->saveRevision($project, 'gallery_upload');
        $site = is_array($project->site_data) ? $project->site_data : [];
        $galleryIds = data_get($site, 'gallery', []);

        foreach ($data['images'] as $image) {
            $path = $image->store('private-uploads', 'local');
            if (!$path) {
                continue;
            }
            $evidence = $project->evidence()->create([
                'kind' => 'upload',
                'label' => $image->getClientOriginalName(),
                'content' => '',
                'status' => 'image_saved',
                'metadata' => [
                    'mime' => $image->getMimeType(),
                    'size' => $image->getSize(),
                    'path' => $path,
                    'alt' => 'Photo shared by the business owner',
                    'caption' => '',
                    'gallery_position' => count($galleryIds),
                    'website_placement' => empty($site['hero_image_evidence_id']) ? 'hero' : 'gallery',
                ],
            ]);
            $galleryIds[] = $evidence->id;
            if (empty($site['hero_image_evidence_id'])) {
                $site['hero_image_evidence_id'] = $evidence->id;
            }
        }

        if (is_array($project->site_data)) {
            $site['gallery'] = array_values($galleryIds);
            $project->site_data = $site;
            $project->save();
        }

        return back()->with('notice', 'Business photos added to the private gallery. They appear publicly only while this website is published.');
    }

    public function updateImage(Request $request, Project $project, Evidence $evidence)
    {
        $project = $this->owned($request, $project);
        abort_unless((int) $evidence->project_id === (int) $project->id && $evidence->kind === 'upload' && $evidence->status === 'image_saved', 404);
        $data = $request->validate([
            'alt' => 'required|string|max:255',
            'caption' => 'nullable|string|max:200',
            'position' => 'required|integer|min:0|max:100',
            'placement' => 'sometimes|in:hero,gallery,unassigned',
        ]);
        $this->saveRevision($project, 'gallery_edit');
        $metadata = $evidence->metadata ?? [];
        $metadata['alt'] = $data['alt'];
        $metadata['caption'] = $data['caption'] ?? '';
        $metadata['gallery_position'] = $data['position'];
        $evidence->update(['metadata' => $metadata]);

        if (is_array($project->site_data) && isset($data['placement'])) {
            $site = $project->site_data;
            $galleryIds = array_values(array_unique(array_map('intval', $site['gallery'] ?? [])));
            $imageId = (int) $evidence->id;
            if ($data['placement'] === 'unassigned') {
                $galleryIds = array_values(array_diff($galleryIds, [$imageId]));
                if ((int) ($site['hero_image_evidence_id'] ?? 0) === $imageId) {
                    $site['hero_image_evidence_id'] = $galleryIds[0] ?? null;
                }
                foreach ($site['services'] ?? [] as &$service) {
                    if (is_array($service) && (int) ($service['image_evidence_id'] ?? 0) === $imageId) unset($service['image_evidence_id']);
                }
                unset($service);
            } elseif ($data['placement'] === 'hero') {
                $previousHero = (int) ($site['hero_image_evidence_id'] ?? 0);
                $site['hero_image_evidence_id'] = $imageId;
                $galleryIds[] = $imageId;
                if ($previousHero && $previousHero !== $imageId) {
                    $metadata['website_placement'] = 'gallery';
                    $project->evidence()->whereKey($previousHero)->update(['metadata' => array_merge(
                        $project->evidence()->find($previousHero)?->metadata ?? [], ['website_placement' => 'gallery']
                    )]);
                }
            } else {
                $galleryIds[] = $imageId;
                if (empty($site['hero_image_evidence_id'])) $site['hero_image_evidence_id'] = $imageId;
            }
            $site['gallery'] = array_values(array_unique($galleryIds));
            $metadata['website_placement'] = $data['placement'];
            $evidence->update(['metadata' => $metadata]);
            $site['image_assignments'][(string) $imageId] = $data['placement'];
            if ($data['placement'] === 'unassigned') unset($site['image_assignments'][(string) $imageId]);
            $project->site_data = $site;
            $project->save();
        }

        return back()->with('notice', 'Photo details saved.');
    }

    public function deleteImage(Request $request, Project $project, Evidence $evidence)
    {
        $project = $this->owned($request, $project);
        abort_unless((int) $evidence->project_id === (int) $project->id && $evidence->kind === 'upload' && $evidence->status === 'image_saved', 404);
        $this->saveRevision($project, 'gallery_remove');
        $path = data_get($evidence->metadata, 'path');
        if (is_string($path)) {
            Storage::disk('local')->delete($path);
        }
        $evidence->businessFacts()->delete();
        $evidence->delete();
        if (is_array($project->site_data)) {
            $site = $project->site_data;
            $site['gallery'] = array_values(array_filter($site['gallery'] ?? [], fn ($id) => (int) $id !== (int) $evidence->id));
            foreach ($site['services'] ?? [] as &$service) {
                if (is_array($service) && (int) ($service['image_evidence_id'] ?? 0) === (int) $evidence->id) {
                    unset($service['image_evidence_id']);
                }
            }
            unset($service);
            $project->site_data = $site;
            $project->save();
        }

        return back()->with('notice', 'Photo removed from the gallery.');
    }

    public function update(Request $request, Project $project)
    {
        $project = $this->owned($request, $project);
        $data = $request->validate([
            'business_name' => 'required|string|max:160',
            'business_category' => 'sometimes|in:beauty,restaurant,portfolio,professional,educational,retail,local_business',
            'city' => 'nullable|string|max:120',
            'business_website' => 'nullable|url|max:2048',
            'business_listing_url' => 'nullable|url|max:2048',
            'phone' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:190',
            'address' => 'nullable|string|max:255',
            'business_description' => 'nullable|string|max:3000',
            'design_styles' => 'nullable|string|max:1200',
            'social_links' => 'nullable|array|max:8',
            'social_links.*' => 'nullable|url|max:2048',
        ]);

        $links = collect($data['social_links'] ?? [])->filter()->all();
        $data['social_links'] = $links;
        $data['sources'] = array_values(array_filter(array_merge([$data['business_website'] ?? null, $data['business_listing_url'] ?? null], array_values($links))));
        $project->update($data);
        $this->syncOwnerEvidence($project);

        return back()->with('notice', 'Business information updated.');
    }

    public function research(Request $request, Project $project, SourceReader $reader, FactExtractor $extractor)
    {
        $project = $this->owned($request, $project);
        $result = $reader->research($project);
        $facts = $extractor->extract($project);

        return back()->with('notice', "Research saved: {$result['links']} submitted links processed, {$result['candidates']} web candidates found, {$facts} new fact candidates extracted.");
    }

    public function confirm(Request $request, Project $project, SourceReader $reader, FactExtractor $extractor)
    {
        $project = $this->owned($request, $project);
        $ids = $request->validate(['evidence' => 'nullable|array', 'evidence.*' => 'integer'])['evidence'] ?? [];
        $candidates = $project->evidence()->whereIn('id', $ids)->where('kind', 'search_result')->where('status', 'needs_confirmation')->get();
        $urls = $candidates->pluck('url')->filter()->all();
        $candidates->each(fn ($candidate) => $candidate->update(['status' => 'confirmed']));
        $reader->readConfirmedCandidates($project, $urls);
        $extractor->extract($project);

        return back()->with('notice', 'Selected matches confirmed and readable pages added as evidence.');
    }

    public function reviewFact(Request $request, Project $project, BusinessFact $fact)
    {
        $project = $this->owned($request, $project);
        abort_unless((int) $fact->project_id === (int) $project->id, 404);
        $status = $request->validate(['status' => 'required|in:confirmed,rejected'])['status'];

        if ($status === 'confirmed' && $fact->conflict_group) {
            $project->businessFacts()->where('conflict_group', $fact->conflict_group)
                ->where('id', '!=', $fact->id)->whereIn('status', ['needs_review', 'confirmed', 'conflict'])
                ->update(['status' => 'rejected']);
        }
        $fact->update(['status' => $status]);

        return back()->with('notice', $status === 'confirmed' ? 'Fact confirmed. Competing values were rejected.' : 'Fact rejected.');
    }

    public function generate(Request $request, Project $project, SiteWriter $writer, FactExtractor $extractor, QuestionResolution $questionResolution, StockImageService $stockImages)
    {
        $project = $this->owned($request, $project);
        try {
            $extractor->extract($project);
            $draft = $writer->generate($project);
            $previous = is_array($project->site_data) ? $project->site_data : [];
            $this->saveRevision($project, 'full_regenerate');
            foreach (['theme', 'custom_sections', 'sections_enabled', 'sections_order', 'inquiry_form_enabled'] as $preservedKey) {
                if (array_key_exists($preservedKey, $previous)) {
                    $draft[$preservedKey] = $previous[$preservedKey];
                }
            }
            $imageSelection = $stockImages->select($project, $draft['services'] ?? [], [
                'images' => $previous['stock_images'] ?? [],
                'context_hash' => $previous['stock_images_context_hash'] ?? null,
            ]);
            $draft['stock_images'] = $imageSelection['images'];
            $draft['stock_images_context_hash'] = $imageSelection['context_hash'];
            $project->site_data = $draft;
            $project->open_questions = $questionResolution->build($project, $draft['question_details'] ?? [], $draft['questions'] ?? []);
            $project->save();
        } catch (\Throwable $exception) {
            return back()->withErrors(['generation' => $exception->getMessage()]);
        }

        $notice = 'Draft generated. Review it before publishing.';
        if (!$imageSelection['images'] && $imageSelection['status'] === 'not_configured') {
            $notice .= ' Add UNSPLASH_ACCESS_KEY to .env to enable relevant illustrative stock photos. Owner-uploaded photos work without it.';
        } elseif ($imageSelection['status'] === 'fallback') {
            $notice .= ' Unsplash could not provide a photo ('.$imageSelection['provider_status'].'); a category-matched local illustration is shown instead.';
        } elseif (!$imageSelection['images'] && in_array($imageSelection['status'], ['unavailable', 'rate_limited'], true)) {
            $notice .= ' Stock photos could not be refreshed right now. Uploaded business photos remain available.';
        }

        return back()->with('notice', $notice);
    }

    public function regenerateStockImages(Request $request, Project $project, StockImageService $stockImages)
    {
        $project = $this->owned($request, $project);
        abort_unless(is_array($project->site_data), 422, 'Generate a draft before changing its illustrative photos.');
        $this->saveRevision($project, 'stock_images');
        $site = $project->site_data;
        $selection = $stockImages->select($project, $site['services'] ?? [], [
            'images' => $site['stock_images'] ?? [],
            'context_hash' => $site['stock_images_context_hash'] ?? null,
        ], true);
        $site['stock_images'] = $selection['images'];
        $site['stock_images_context_hash'] = $selection['context_hash'];
        $project->site_data = $site;
        $project->save();

        $notice = match ($selection['status']) {
            'ready' => 'Illustrative photos refreshed. Your uploaded photos always take priority.',
            'not_configured' => 'Set UNSPLASH_ACCESS_KEY in .env to refresh illustrative photos.',
            'owner_photos_priority' => 'This project has owner-uploaded photos, so they remain the images used on the website.',
            'rate_limited' => 'The photo provider is rate-limited right now. Try again later.',
            'fallback' => 'Unsplash could not provide a photo ('.$selection['provider_status'].'); a category-matched local illustration is shown instead.',
            default => 'Relevant stock photos were not available. The website will continue without unsupported or unrelated images.',
        };

        return back()->with('notice', $notice);
    }

    public function startQuestion(Request $request, Project $project, string $questionId, QuestionResolution $questions)
    {
        $project = $this->owned($request, $project);
        $question = $questions->start($project, $questionId);
        abort_if(!$question, 404);

        return redirect()->to(route('projects.show', $project).'#'.$question['destination']['anchor']);
    }

    public function resolveQuestion(Request $request, Project $project, string $questionId, QuestionResolution $questions)
    {
        $project = $this->owned($request, $project);
        $question = $questions->confirmResolved($project, $questionId);
        abort_if(!$question, 404);

        return redirect()->route('projects.show', $project)->with('notice', 'Your resolution was recorded. New relevant information can reopen this question.');
    }

    public function editSection(Request $request, Project $project)
    {
        $project = $this->owned($request, $project);
        $data = $request->validate(['section' => 'required|in:headline,tagline,hero_description,about,services,why_choose_us,contact', 'value' => 'required|string|max:12000']);
        if (in_array($data['section'], ['services', 'why_choose_us', 'contact'], true)) {
            $decoded = json_decode($data['value'], true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                return back()->withErrors(['value' => 'Enter a valid JSON array for this section.'])->withInput();
            }
            foreach ($decoded as $item) {
                if (!is_array($item) && !is_string($item)) {
                    return back()->withErrors(['value' => 'Each item in this section must be text or an object.'])->withInput();
                }
            }
        } else {
            $decoded = $data['value'];
        }
        $site = $project->site_data ?? [];
        $this->saveRevision($project, 'edit', $data['section']);
        $site[$data['section']] = $decoded;
        $site['citations'][$data['section']] = [];
        $site['manual_sections'] = array_values(array_unique(array_merge($site['manual_sections'] ?? [], [$data['section']])));
        $project->site_data = $site;
        $project->save();

        return back()->with('notice', 'Section saved.');
    }

    public function updateSections(Request $request, Project $project)
    {
        $project = $this->owned($request, $project);
        abort_unless(is_array($project->site_data), 422, 'Generate a draft before arranging its sections.');
        $data = $request->validate([
            'enabled' => 'nullable|array',
            'enabled.*' => 'string|max:80',
            'order' => 'required|array',
            'order.*' => 'integer|min:0|max:100',
            'inquiry_form_enabled' => 'nullable|boolean',
        ]);
        $allowed = ['about', 'services', 'why_choose_us', 'gallery', 'verified_prices', 'contact'];
        $site = $project->site_data;
        $customKeys = collect($site['custom_sections'] ?? [])->map(fn ($section) => 'custom-'.($section['id'] ?? ''))->filter()->all();
        $allKeys = array_merge($allowed, $customKeys);
        $this->saveRevision($project, 'sections');
        $site['sections_enabled'] = array_values(array_intersect($allKeys, $data['enabled'] ?? []));
        $site['inquiry_form_enabled'] = (bool) ($data['inquiry_form_enabled'] ?? false);
        $order = [];
        foreach ($allKeys as $index => $section) {
            $currentPosition = array_search($section, $site['sections_order'] ?? [], true);
            $order[$section] = (int) ($data['order'][$section] ?? ($currentPosition === false ? $index : $currentPosition));
        }
        asort($order);
        $site['sections_order'] = array_keys($order);
        $project->site_data = $site;
        $project->save();

        return back()->with('notice', 'Website sections and their order were saved.');
    }

    public function updateServices(Request $request, Project $project)
    {
        $project = $this->owned($request, $project);
        abort_unless(is_array($project->site_data), 422, 'Generate a draft before managing services.');
        $data = $request->validate([
            'services' => 'nullable|array|max:24',
            'services.*.name' => 'required|string|max:120',
            'services.*.description' => 'required|string|max:800',
            'services.*.price' => 'nullable|string|max:80',
            'services.*.image_evidence_id' => 'nullable|integer',
        ]);

        $services = [];
        foreach ($data['services'] ?? [] as $service) {
            $imageId = $service['image_evidence_id'] ?? null;
            if ($imageId && !$project->evidence()->whereKey($imageId)->where('kind', 'upload')->where('status', 'image_saved')->exists()) {
                return back()->withErrors(['services' => 'Choose a photo uploaded to this project.'])->withInput();
            }
            $entry = ['name' => trim($service['name']), 'description' => trim($service['description'])];
            if (filled($service['price'] ?? null)) $entry['price'] = trim($service['price']);
            if ($imageId) $entry['image_evidence_id'] = (int) $imageId;
            $services[] = $entry;
        }

        $site = $project->site_data;
        $this->saveRevision($project, 'edit', 'services');
        $site['services'] = $services;
        $site['citations']['services'] = [];
        $site['manual_sections'] = array_values(array_unique(array_merge($site['manual_sections'] ?? [], ['services'])));
        $project->site_data = $site;
        $project->save();

        return back()->with('notice', 'Services saved. Owner-entered prices and descriptions are shown as provided.');
    }

    public function updateTheme(Request $request, Project $project)
    {
        $project = $this->owned($request, $project);
        abort_unless(is_array($project->site_data), 422, 'Generate a draft before customizing its theme.');
        $theme = $request->validate(['theme' => 'required|in:ocean,forest,sunset,luxury_editorial,modern_minimal,premium_boutique,creative_contemporary,elegant_traditional'])['theme'];
        $site = $project->site_data;
        $this->saveRevision($project, 'theme');
        $site['theme'] = $theme;
        $project->site_data = $site;
        $project->save();

        return back()->with('notice', 'Website theme updated.');
    }

    public function regenerate(Request $request, Project $project, SiteWriter $writer, FactExtractor $extractor, QuestionResolution $questionResolution)
    {
        $project = $this->owned($request, $project);
        $section = $request->validate(['section' => 'required|in:headline,tagline,hero_description,about,services,why_choose_us,contact'])['section'];
        try {
            $extractor->extract($project);
            $fresh = $writer->generate($project);
            $site = $project->site_data ?? [];
            $this->saveRevision($project, 'regenerate', $section);
            $site[$section] = $fresh[$section] ?? '';
            if ($section !== 'contact') {
                $site['citations'][$section] = $fresh['citations'][$section] ?? [];
            }
            $site['manual_sections'] = array_values(array_diff($site['manual_sections'] ?? [], [$section]));
            $project->site_data = $site;
            $project->open_questions = $questionResolution->build($project, $fresh['question_details'] ?? [], $fresh['questions'] ?? []);
            $project->save();
        } catch (\Throwable $exception) {
            return back()->withErrors(['generation' => $exception->getMessage()]);
        }

        return back()->with('notice', 'Section regenerated from confirmed evidence.');
    }

    public function restoreRevision(Request $request, Project $project, ProjectRevision $revision)
    {
        $project = $this->owned($request, $project);
        abort_unless((int) $revision->project_id === (int) $project->id, 404);
        $this->saveRevision($project, 'before_restore');
        $project->site_data = $revision->site_data;
        $project->open_questions = $revision->open_questions ?? [];
        $project->save();

        return back()->with('notice', 'Website draft restored from revision.');
    }

    public function publish(Request $request, Project $project)
    {
        $project = $this->owned($request, $project);
        abort_unless(is_array($project->site_data), 422, 'Generate a draft first.');
        if (!$project->slug) {
            $project->slug = $this->availablePublicSlug($project);
        }
        $project->status = 'published';
        $project->save();

        return back()->with('notice', 'Website published.');
    }

    public function unpublish(Request $request, Project $project)
    {
        $project = $this->owned($request, $project);
        $project->status = 'draft';
        $project->save();

        return back()->with('notice', 'Website unpublished.');
    }

    public function publishedSite(string $slug, StockImageService $stockImages)
    {
        $p = Project::where('slug', $slug)->where('status', 'published')->firstOrFail();
        $this->loadGallery($p);

        return view('public', ['p' => $p, 'fallbackImages' => $stockImages->fallbackForProject($p)['images']]);
    }

    private function owned(Request $request, Project $project): Project
    {
        abort_unless((int) $project->user_id === (int) $request->user()->id, 404);

        return $project;
    }

    private function syncOwnerEvidence(Project $project): void
    {
        $project->evidence()->where('kind', 'owner_input')->where('status', 'confirmed')->get()->each(function ($evidence) {
            $evidence->businessFacts()->update(['status' => 'superseded']);
            $evidence->update(['status' => 'superseded']);
        });

        $fields = [
            'business_name' => ['Business name', $project->business_name],
            'business_category' => ['Business category', $project->business_category],
            'city' => ['City', $project->city],
            'phone' => ['Phone', $project->phone],
            'email' => ['Email', $project->email],
            'address' => ['Address', $project->address],
            'business_website' => ['Business website', $project->business_website],
            'business_listing_url' => ['Google Business listing', $project->business_listing_url],
            'business_description' => ['Business description', $project->business_description],
            'design_styles' => ['Design styles offered', $project->design_styles],
        ];

        foreach ($fields as $key => [$label, $value]) {
            if (is_string($value) && trim($value) !== '') {
                $project->evidence()->create(['kind' => 'owner_input', 'label' => $label.' (owner-provided)', 'content' => trim($value), 'status' => 'confirmed', 'metadata' => ['fact_key' => $key]]);
            }
        }

        foreach ($project->social_links ?? [] as $network => $url) {
            if (is_string($url) && trim($url) !== '') {
                $project->evidence()->create(['kind' => 'owner_input', 'label' => $network.' profile (owner-provided)', 'url' => $url, 'content' => $url, 'status' => 'confirmed', 'metadata' => ['fact_key' => 'social_profile']]);
            }
        }
    }

    private function saveRevision(Project $project, string $action, ?string $section = null): void
    {
        if (!is_array($project->site_data)) {
            return;
        }

        $project->revisions()->create([
            'action' => $action,
            'section' => $section,
            'site_data' => $project->site_data,
            'open_questions' => $project->open_questions ?? [],
        ]);
    }

    private function availablePublicSlug(Project $project): string
    {
        $base = Str::slug(mb_substr($project->business_name, 0, 140)) ?: 'business';

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $slug = $base.'-'.Str::lower(Str::random(10));
            if (!Project::where('slug', $slug)->exists()) {
                return $slug;
            }
        }

        abort(503, 'A public URL could not be reserved. Please try publishing again.');
    }

    private function loadGallery(Project $project): void
    {
        $site = $project->site_data ?? [];
        $query = $project->evidence()->where('kind', 'upload')->where('status', 'image_saved');
        if (array_key_exists('gallery', $site)) {
            $ids = is_array($site['gallery']) ? $site['gallery'] : [];
            if (!empty($site['hero_image_evidence_id'])) $ids[] = $site['hero_image_evidence_id'];
            $serviceImages = collect($site['services'] ?? [])->pluck('image_evidence_id')->filter()->all();
            $ids = array_values(array_unique(array_merge($ids, $serviceImages)));
            $query->whereIn('id', $ids);
        }
        $images = $query->get()
            ->filter(fn ($image) => in_array(strtolower((string) data_get($image->metadata, 'mime')), ['image/jpeg', 'image/png', 'image/webp'], true)
                && is_string(data_get($image->metadata, 'path'))
                && Storage::disk('local')->exists(data_get($image->metadata, 'path')))
            ->sortBy(fn ($image) => (int) data_get($image->metadata, 'gallery_position', $image->id))
            ->values();
        $project->setRelation('galleryImages', $images);
    }

    private function serveBusinessImage(Evidence $evidence, bool $public)
    {
        abort_unless($evidence->kind === 'upload' && $evidence->status === 'image_saved', 404);
        $mime = strtolower((string) data_get($evidence->metadata, 'mime'));
        abort_unless(in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true), 404);
        $path = data_get($evidence->metadata, 'path');
        abort_unless(is_string($path) && Storage::disk('local')->exists($path), 404);

        return response()->file(Storage::disk('local')->path($path), [
            'Content-Type' => $mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => $public ? 'public, max-age=3600' : 'private, no-store',
        ]);
    }
}

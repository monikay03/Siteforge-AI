<?php

namespace Tests\Feature;

use App\Models\BusinessFact;
use App\Models\Evidence;
use App\Models\Project;
use App\Models\User;
use App\Services\SiteWriter;
use App\Services\DocumentTextExtractor;
use App\Services\FactExtractor;
use App\Services\QuestionResolution;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class WebsiteBuilderTest extends TestCase
{
    use RefreshDatabase;

    public function test_site_writer_returns_cited_sections_and_keeps_confirmed_contact_local(): void
    {
        config([
            'services.ai.provider' => 'groq',
            'services.groq.key' => 'test-secret-key',
            'services.groq.model' => 'openai/gpt-oss-120b',
        ]);

        $owner = User::create(['name' => 'Owner', 'email' => 'generation@example.test', 'password' => Hash::make('password')]);
        $project = $owner->projects()->create([
            'owner_token' => hash('sha256', Str::random(24)),
            'business_name' => 'Sample Atelier',
            'business_category' => 'beauty',
            'city' => 'Jaipur',
            'phone' => '+91 98765 43210',
            'email' => 'owner@example.test',
            'address' => '12 Example Road, Jaipur',
        ]);
        $name = $project->evidence()->create([
            'kind' => 'owner_input', 'label' => 'Business name (owner-provided)', 'content' => 'Sample Atelier',
            'status' => 'confirmed', 'metadata' => ['fact_key' => 'business_name'],
        ]);
        $description = $project->evidence()->create([
            'kind' => 'owner_input', 'label' => 'Business description (owner-provided)',
            'content' => 'A small beauty studio. Call +91 98765 43210. Email: owner@example.test. Address: 12 Example Road, Jaipur.',
            'status' => 'confirmed', 'metadata' => ['fact_key' => 'business_description'],
        ]);
        foreach ([
            ['phone', '+91 98765 43210'],
            ['email', 'owner@example.test'],
            ['address', '12 Example Road, Jaipur'],
        ] as [$key, $value]) {
            $evidence = $project->evidence()->create([
                'kind' => 'owner_input', 'label' => ucfirst($key), 'content' => $value,
                'status' => 'confirmed', 'metadata' => ['fact_key' => $key],
            ]);
            BusinessFact::create([
                'project_id' => $project->id, 'evidence_id' => $evidence->id, 'fact_key' => $key,
                'value' => $value, 'value_hash' => hash('sha256', mb_strtolower($value)), 'status' => 'confirmed',
            ]);
        }

        $generated = [
            'headline' => 'Thoughtful beauty, shaped around you', 'headline_source_ids' => ['owner-'.$name->id],
            'tagline' => 'A calm, personal beauty experience', 'tagline_source_ids' => ['owner-'.$description->id],
            'hero_description' => 'A small beauty studio.', 'hero_description_source_ids' => ['owner-'.$description->id],
            'about' => 'A small beauty studio.', 'about_source_ids' => ['owner-'.$description->id],
            'services' => [
                ['name' => 'Beauty services', 'description' => 'Personal appointments in a calm studio.', 'source_ids' => ['owner-'.$description->id]],
                ['name' => 'Unsupported service', 'description' => 'This citation must be rejected.', 'source_ids' => ['invented-source-id']],
            ],
            'why_choose_us' => [['text' => 'A small independent studio.', 'source_ids' => ['owner-'.$description->id]]],
            'questions' => [],
            'question_details' => [],
        ];
        Http::fake(['api.groq.com/*' => Http::response([
            'choices' => [['message' => ['content' => json_encode($generated)], 'finish_reason' => 'stop']],
        ], 200)]);

        $site = app(SiteWriter::class)->generate($project);

        $this->assertSame('Thoughtful beauty, shaped around you', $site['headline']);
        $this->assertCount(1, $site['services']);
        $this->assertSame([], $site['testimonials']);
        $this->assertContains('+91 98765 43210', array_column($site['contact'], 'value'));
        $this->assertContains('owner@example.test', array_column($site['contact'], 'value'));
        $this->assertContains('12 Example Road, Jaipur', array_column($site['contact'], 'value'));
        $project->site_data = $site;
        $project->save();
        $this->actingAs($owner)->get(route('projects.show', $project))->assertOk()->assertSee('Draft sources')->assertSee('why choose us');
        Http::assertSent(function (ClientRequest $request) {
            $body = json_encode($request->data());

            return $request->url() === 'https://api.groq.com/openai/v1/chat/completions'
                && $request->data()['store'] === false
                && $request->data()['response_format']['type'] === 'json_schema'
                && !str_contains($body, '+91 98765 43210')
                && !str_contains($body, 'owner@example.test')
                && !str_contains($body, '12 Example Road');
        });
    }

    public function test_preview_is_private_and_unpublished_sites_are_not_public(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => Hash::make('password')]);
        $project = $owner->projects()->create([
            'owner_token' => hash('sha256', 'user:'.$owner->id),
            'business_name' => 'Private Draft', 'business_category' => 'professional',
            'slug' => 'private-draft-unique', 'status' => 'draft',
            'site_data' => ['headline' => 'Private headline'],
        ]);

        $this->get(route('projects.preview', $project))->assertRedirect(route('login'));
        $this->get(route('public', $project->slug))->assertNotFound();
        $this->actingAs($owner)->get(route('projects.preview', $project))
            ->assertOk()->assertSee('Private headline')->assertSee('noindex,nofollow', false);

        $other = User::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => Hash::make('password')]);
        $this->actingAs($other)->get(route('projects.preview', $project))->assertNotFound();
    }

    public function test_owner_can_publish_and_unpublish_a_project_with_unique_public_slug(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'publish@example.test', 'password' => Hash::make('password')]);
        $project = $owner->projects()->create([
            'owner_token' => hash('sha256', 'user:'.$owner->id),
            'business_name' => 'Same Name Business', 'business_category' => 'retail',
            'site_data' => ['headline' => 'Owner-provided website'],
        ]);
        $other = Project::create([
            'owner_token' => hash('sha256', Str::random(24)), 'business_name' => 'Same Name Business',
            'business_category' => 'retail', 'slug' => 'same-name-business-existing', 'status' => 'published',
            'site_data' => ['headline' => 'Another owner'],
        ]);

        $this->actingAs($owner)->post(route('projects.publish', $project))->assertRedirect();
        $project->refresh();
        $this->assertSame('published', $project->status);
        $this->assertNotSame($other->slug, $project->slug);
        $this->get(route('public', $project->slug))->assertOk()->assertSee('Owner-provided website');

        $this->actingAs($owner)->post(route('projects.unpublish', $project))->assertRedirect();
        $this->assertSame('draft', $project->fresh()->status);
        $this->get(route('public', $project->slug))->assertNotFound();
    }

    public function test_owner_can_hide_and_reorder_optional_public_sections(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'sections@example.test', 'password' => Hash::make('password')]);
        $project = $owner->projects()->create([
            'owner_token' => hash('sha256', 'user:'.$owner->id), 'business_name' => 'Sections Business',
            'business_category' => 'professional', 'slug' => 'sections-business-test', 'status' => 'published',
            'site_data' => [
                'headline' => 'Welcome', 'about' => 'Owner provided about text',
                'services' => [['name' => 'Consulting', 'description' => 'Owner supplied service']],
                'sections_enabled' => ['about', 'services'],
                'sections_order' => ['services', 'about', 'why_choose_us', 'gallery', 'verified_prices', 'contact'],
            ],
        ]);

        $this->actingAs($owner)->put(route('projects.sections', $project), [
            'enabled' => ['about', 'services'],
            'order' => ['about' => 1, 'services' => 0, 'why_choose_us' => 2, 'gallery' => 3, 'verified_prices' => 4, 'contact' => 5],
        ])->assertRedirect();

        $project->refresh();
        $this->assertSame(['services', 'about', 'why_choose_us', 'gallery', 'verified_prices', 'contact'], $project->site_data['sections_order']);
        $page = $this->get(route('public', $project->slug))->assertOk()->getContent();
        $this->assertStringContainsString('style="order:1"', $page);
        $this->assertStringContainsString('style="order:2"', $page);
        $this->assertStringContainsString('display:flex;flex-direction:column', $page);
        $this->assertStringNotContainsString('Why choose Sections Business', $page);
    }

    public function test_docx_upload_text_can_be_extracted_without_external_service(): void
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'siteforge-document-'.Str::random(8).'.docx';
        $archive = new \ZipArchive();
        $this->assertSame(true, $archive->open($path, \ZipArchive::CREATE));
        $archive->addFromString('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Owner confirmed service list</w:t></w:r></w:p></w:body></w:document>');
        $archive->close();
        $file = new \Illuminate\Http\UploadedFile($path, 'business.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', null, true);

        $result = app(DocumentTextExtractor::class)->extract($file);

        $this->assertSame('ready', $result['status']);
        $this->assertSame('Owner confirmed service list', $result['content']);
        unlink($path);
    }

    public function test_public_inquiry_is_validated_stored_privately_and_project_scoped(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'inquiry-owner@example.test', 'password' => Hash::make('password')]);
        $project = $owner->projects()->create([
            'owner_token' => hash('sha256', 'user:'.$owner->id), 'business_name' => 'Inquiry Business',
            'business_category' => 'professional', 'slug' => 'inquiry-business-test', 'status' => 'published',
            'site_data' => [
                'headline' => 'A supported website', 'contact' => [], 'services' => [['name' => 'Consulting']],
                'inquiry_form_enabled' => true,
            ],
        ]);

        $this->get(route('public', $project->slug))->assertOk()->assertSee('Send an inquiry');
        $this->post(route('public.inquiries.store', $project->slug), [
            'customer_name' => 'Customer Example', 'email' => 'customer@example.test', 'phone' => '+1 555 0101',
            'service' => 'Consulting', 'message' => 'Please contact me about an appointment.',
        ])->assertRedirect();
        $this->assertSame(1, $project->inquiries()->where('customer_name', 'Customer Example')
            ->where('email', 'customer@example.test')->where('service', 'Consulting')->count());
        $this->get(route('public', $project->slug))->assertOk()->assertDontSee('customer@example.test');

        $other = User::create(['name' => 'Other', 'email' => 'inquiry-other@example.test', 'password' => Hash::make('password')]);
        $this->actingAs($other)->get(route('projects.inquiries', $project))->assertNotFound();
        $inquiry = $project->inquiries()->firstOrFail();
        $this->actingAs($owner)->get(route('projects.inquiries', $project))->assertOk()->assertSee('customer@example.test');
        $this->actingAs($owner)->patch(route('projects.inquiries.read', [$project, $inquiry]))->assertRedirect();
        $this->assertNotNull($inquiry->fresh()->read_at);
    }

    public function test_owner_can_update_services_without_losing_the_rest_of_the_draft(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'services-owner@example.test', 'password' => Hash::make('password')]);
        $project = $owner->projects()->create([
            'owner_token' => hash('sha256', 'user:'.$owner->id), 'business_name' => 'Services Business',
            'business_category' => 'beauty', 'site_data' => [
                'headline' => 'Supported headline', 'about' => 'Existing about', 'theme' => 'forest',
                'services' => [['name' => 'Old service', 'description' => 'Old text']],
            ],
        ]);

        $this->actingAs($owner)->put(route('projects.services', $project), [
            'services' => [
                ['name' => 'New service', 'description' => 'Details entered by the owner.', 'price' => '$45–$60'],
                ['name' => 'Second service', 'description' => 'Second owner supplied description.'],
            ],
        ])->assertRedirect();

        $site = $project->fresh()->site_data;
        $this->assertSame('Supported headline', $site['headline']);
        $this->assertSame('Existing about', $site['about']);
        $this->assertSame('forest', $site['theme']);
        $this->assertSame('$45–$60', $site['services'][0]['price']);
        $this->assertCount(2, $site['services']);
    }

    public function test_custom_sections_support_owner_scoped_create_edit_duplicate_and_delete(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'custom-sections@example.test', 'password' => Hash::make('password')]);
        $project = $owner->projects()->create([
            'owner_token' => hash('sha256', 'user:'.$owner->id), 'business_name' => 'Custom Sections',
            'business_category' => 'professional', 'slug' => 'custom-sections-test', 'status' => 'published',
            'site_data' => ['headline' => 'Supported', 'about' => 'Existing content'],
        ]);

        $this->actingAs($owner)->post(route('projects.custom-sections.store', $project), [
            'title' => 'Frequently asked questions', 'type' => 'faq',
            'content' => "Do you take bookings?: Contact us to ask.\nWhere are you?: Details are on the contact page.",
        ])->assertRedirect();
        $project->refresh();
        $section = $project->site_data['custom_sections'][0];
        $key = 'custom-'.$section['id'];
        $this->assertContains($key, $project->site_data['sections_enabled']);
        $this->get(route('public', $project->slug))->assertOk()->assertSee('Frequently asked questions')->assertSee('Do you take bookings?');

        $this->actingAs($owner)->put(route('projects.custom-sections.update', [$project, $section['id']]), [
            'title' => 'Questions and answers', 'type' => 'faq', 'content' => '<script>alert(1)</script>', 'visible' => '1',
        ])->assertRedirect();
        $this->get(route('public', $project->slug))->assertOk()->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);

        $this->actingAs($owner)->post(route('projects.custom-sections.duplicate', [$project, $section['id']]))->assertRedirect();
        $this->assertCount(2, $project->fresh()->site_data['custom_sections']);
        $other = User::create(['name' => 'Other', 'email' => 'custom-other@example.test', 'password' => Hash::make('password')]);
        $this->actingAs($other)->delete(route('projects.custom-sections.destroy', [$project, $section['id']]))->assertNotFound();
        $this->actingAs($owner)->delete(route('projects.custom-sections.destroy', [$project, $section['id']]))->assertRedirect();
        $this->assertCount(1, $project->fresh()->site_data['custom_sections']);
    }

    public function test_testimonial_template_requires_owner_confirmation(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'testimonial-owner@example.test', 'password' => Hash::make('password')]);
        $project = $owner->projects()->create([
            'owner_token' => hash('sha256', 'user:'.$owner->id), 'business_name' => 'Testimonials Business',
            'business_category' => 'professional', 'slug' => 'testimonials-business-test', 'status' => 'published',
            'site_data' => ['headline' => 'Supported'],
        ]);

        $this->actingAs($owner)->from(route('projects.show', $project))->post(route('projects.custom-sections.store', $project), [
            'title' => 'Client feedback', 'type' => 'testimonials', 'content' => 'This is a sample quote.',
        ])->assertRedirect(route('projects.show', $project))->assertSessionHasErrors('testimonial_confirmed');
        $this->assertSame([], $project->fresh()->site_data['custom_sections'] ?? []);

        $this->post(route('projects.custom-sections.store', $project), [
            'title' => 'Client feedback', 'type' => 'testimonials', 'content' => 'A real, approved quote.',
            'testimonial_confirmed' => '1',
        ])->assertRedirect();
        $this->get(route('public', $project->slug))->assertOk()->assertSee('Owner-confirmed testimonials')->assertSee('A real, approved quote.');
    }

    public function test_full_ai_regeneration_preserves_owner_builder_configuration(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'regenerate-owner@example.test', 'password' => Hash::make('password')]);
        $project = $owner->projects()->create([
            'owner_token' => hash('sha256', 'user:'.$owner->id), 'business_name' => 'Preserved Builder',
            'business_category' => 'professional', 'site_data' => [
                'headline' => 'Old heading', 'theme' => 'sunset', 'sections_enabled' => ['about', 'custom-abc'],
                'sections_order' => ['custom-abc', 'about'], 'inquiry_form_enabled' => true,
                'custom_sections' => [['id' => 'abc', 'title' => 'Owner-created', 'type' => 'faq', 'content' => 'Question: Answer', 'visible' => true]],
            ],
        ]);
        $writer = \Mockery::mock(SiteWriter::class);
        $writer->shouldReceive('generate')->once()->withArgs(fn ($received) => $received->is($project))
            ->andReturn(['headline' => 'New AI heading', 'questions' => []]);
        app()->instance(SiteWriter::class, $writer);
        $extractor = \Mockery::mock(FactExtractor::class);
        $extractor->shouldReceive('extract')->once()->withArgs(fn ($received) => $received->is($project));
        app()->instance(FactExtractor::class, $extractor);

        $this->actingAs($owner)->post(route('projects.generate', $project))->assertRedirect();

        $site = $project->fresh()->site_data;
        $this->assertSame('New AI heading', $site['headline']);
        $this->assertSame('sunset', $site['theme']);
        $this->assertSame(['custom-abc', 'about'], $site['sections_order']);
        $this->assertTrue($site['inquiry_form_enabled']);
        $this->assertSame('Owner-created', $site['custom_sections'][0]['title']);
    }

    public function test_private_project_photo_is_owner_scoped_and_not_public_until_published(): void
    {
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'siteforge-photo-test-'.Str::random(8);
        mkdir($root, 0777, true);
        config(['filesystems.disks.local.root' => $root]);
        Storage::forgetDisk('local');
        $owner = User::create(['name' => 'Owner', 'email' => 'image@example.test', 'password' => Hash::make('password')]);
        $project = $owner->projects()->create([
            'owner_token' => hash('sha256', 'user:'.$owner->id), 'business_name' => 'Image Business',
            'business_category' => 'beauty', 'slug' => 'image-business-unique', 'status' => 'draft',
            'site_data' => ['gallery' => []],
        ]);
        Storage::disk('local')->put('private-uploads/photo.jpg', 'safe test image bytes');
        $image = $project->evidence()->create([
            'kind' => 'upload', 'label' => 'photo.jpg', 'content' => '', 'status' => 'image_saved',
            'metadata' => ['path' => 'private-uploads/photo.jpg', 'mime' => 'image/jpeg', 'size' => 20],
        ]);
        Storage::disk('local')->put('private-uploads/photo-two.jpg', 'another safe test image');
        $secondImage = $project->evidence()->create([
            'kind' => 'upload', 'label' => 'photo-two.jpg', 'content' => '', 'status' => 'image_saved',
            'metadata' => ['path' => 'private-uploads/photo-two.jpg', 'mime' => 'image/jpeg', 'size' => 25],
        ]);
        $project->update(['site_data' => ['theme' => 'modern_minimal', 'hero_image_evidence_id' => $image->id, 'gallery' => [$image->id, $secondImage->id]]]);

        $this->actingAs($owner)->get(route('projects.images.show', [$project, $image]))->assertOk();
        $this->get(route('projects.preview', $project))->assertOk()->assertSee(route('projects.images.show', [$project, $image]), false);
        $this->get(route('public.images', [$project->slug, $image]))->assertNotFound();
        $this->put(route('projects.images.update', [$project, $image]), [
            'alt' => 'Original private photo', 'caption' => '', 'position' => 0, 'placement' => 'unassigned',
        ])->assertRedirect();
        $this->assertTrue(Storage::disk('local')->exists('private-uploads/photo.jpg'), 'Changing placement must preserve the private original.');
        $this->assertSame('image_saved', $image->fresh()?->status);
        $this->assertSame([$secondImage->id], $project->fresh()->site_data['gallery']);
        $this->assertSame($secondImage->id, $project->fresh()->site_data['hero_image_evidence_id']);
        $this->get(route('projects.preview', $project))->assertOk()->assertSee(route('projects.images.show', [$project, $secondImage]), false);
        $project->update(['status' => 'published']);
        $this->get(route('public.images', [$project->slug, $image]))->assertOk();
        Storage::disk('local')->deleteDirectory('private-uploads');
        rmdir($root);
    }

    public function test_question_types_map_to_real_workspace_destinations_and_merge_duplicates(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'questions@example.test', 'password' => Hash::make('password')]);
        $project = $owner->projects()->create([
            'owner_token' => hash('sha256', 'user:'.$owner->id), 'business_name' => 'Question Studio',
            'business_category' => 'beauty', 'site_data' => ['services' => []],
        ]);
        $types = [
            'business_services' => 'services-editor', 'design_styles' => 'design-styles',
            'business_description' => 'business-description', 'contact_email' => 'contact-email',
            'contact_phone' => 'contact-phone', 'business_address' => 'business-address',
            'source_fact_review' => 'extracted-facts', 'rejected_source' => 'extracted-facts',
            'source_access' => 'sources-research', 'gallery_images' => 'gallery-editor',
            'service_prices' => 'services-editor', 'testimonials' => 'custom-sections-editor',
            'website_content' => 'website-draft', 'other' => 'business-description',
        ];
        $details = [];
        foreach ($types as $type => $anchor) {
            $details[] = ['type' => $type, 'title' => ucfirst(str_replace('_', ' ', $type)), 'reason' => 'Owner action needed.', 'fact_key' => '', 'source_ids' => []];
        }
        $questions = app(QuestionResolution::class)->build($project, $details);
        foreach ($types as $type => $anchor) {
            $question = collect($questions)->firstWhere('type', $type);
            $this->assertNotNull($question, $type);
            $this->assertSame($anchor, $question['destination']['anchor'], $type);
        }

        $legacy = app(QuestionResolution::class)->build($project, [], [
            'What specific mehendi services does this business offer?',
            'What specific mehndi services does Question Studio provide?',
        ]);
        $this->assertSame(1, collect($legacy)->where('type', 'business_services')->count());
    }

    public function test_guided_question_navigation_preserves_project_and_only_resolves_after_saved_data(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'navigation@example.test', 'password' => Hash::make('password')]);
        $project = $owner->projects()->create([
            'owner_token' => hash('sha256', 'user:'.$owner->id), 'business_name' => 'Navigation Studio',
            'business_category' => 'professional', 'site_data' => ['services' => []],
        ]);

        $this->actingAs($owner)->get(route('projects.show', $project))->assertOk()
            ->assertSee('Questions to resolve')->assertSee('Business workspace → Services Offered', false)
            ->assertSee(route('projects.questions.start', [$project, 'q-business_services']), false);
        $this->post(route('projects.questions.start', [$project, 'q-business_services']))
            ->assertRedirect(route('projects.show', $project).'#services-editor');
        $this->assertSame('in_progress', collect(app(QuestionResolution::class)->build($project->fresh()))
            ->firstWhere('id', 'q-business_services')['status']);

        $project->refresh();
        $site = $project->site_data;
        $site['services'] = [['name' => 'Verified service', 'description' => 'Owner supplied.']];
        $project->site_data = $site;
        $project->save();
        $this->assertSame('resolved', collect(app(QuestionResolution::class)->build($project->fresh()))
            ->firstWhere('id', 'q-business_services')['status']);

        $other = User::create(['name' => 'Other', 'email' => 'other-navigation@example.test', 'password' => Hash::make('password')]);
        $this->actingAs($other)->post(route('projects.questions.start', [$project, 'q-business_services']))->assertNotFound();
    }

    public function test_question_history_is_separate_persistent_and_does_not_count_resolved_work_as_active(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'question-history@example.test', 'password' => Hash::make('password')]);
        $project = $owner->projects()->create([
            'owner_token' => hash('sha256', 'user:'.$owner->id), 'business_name' => 'History Studio',
            'business_category' => 'professional', 'site_data' => ['services' => []],
            'open_questions' => [collect(app(QuestionResolution::class)->build(new Project(['business_name' => 'History Studio', 'business_category' => 'professional', 'site_data' => ['services' => []]])))->firstWhere('id', 'q-business_services')],
        ]);
        $this->actingAs($owner)->get(route('projects.show', $project))->assertOk()->assertSee('Resolve Now · Go to Section');
        $this->post(route('projects.questions.start', [$project, 'q-business_services']))->assertRedirect();
        $this->assertSame('in_progress', collect(app(QuestionResolution::class)->build($project->fresh()))->firstWhere('id', 'q-business_services')['status']);
        $this->post(route('projects.questions.resolve', [$project, 'q-business_services']))->assertRedirect();

        $page = $this->get(route('projects.show', $project))->assertOk()->assertSee('All questions resolved!')
            ->assertSee('Resolved Questions (1)')->assertSee('aria-valuenow="1"', false);
        $html = $page->getContent();
        $historyStart = strpos($html, '<details class="mt-5 rounded-xl border border-slate-200 bg-slate-50">');
        $this->assertNotFalse($historyStart);
        $this->assertSame(1, substr_count(substr($html, $historyStart), 'Which services does this business offer?'));
        $this->assertSame('resolved', collect($project->fresh()->open_questions)->firstWhere('id', 'q-business_services')['status']);
    }

    public function test_source_questions_link_to_the_source_and_require_an_explicit_review_decision(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'source-review@example.test', 'password' => Hash::make('password')]);
        $project = $owner->projects()->create([
            'owner_token' => hash('sha256', 'user:'.$owner->id), 'business_name' => 'Source Studio',
            'business_category' => 'professional', 'site_data' => ['services' => []],
        ]);
        $evidence = $project->evidence()->create([
            'kind' => 'link', 'label' => 'Business profile', 'url' => 'https://example.test/profile',
            'content' => 'Contact details found on profile.', 'status' => 'ready',
        ]);
        BusinessFact::create([
            'project_id' => $project->id, 'evidence_id' => $evidence->id, 'fact_key' => 'email',
            'value' => 'hello@example.test', 'value_hash' => hash('sha256', 'hello@example.test'), 'status' => 'needs_review',
        ]);

        $question = collect(app(QuestionResolution::class)->build($project->fresh()))->firstWhere('type', 'source_fact_review');
        $this->assertSame('pending', $question['status']);
        $this->assertSame('extracted-facts', $question['destination']['anchor']);
        $this->assertSame('source-evidence-'.$evidence->id, $question['sources'][0]['anchor']);
        $project->open_questions = [$question];
        $project->save();

        $this->actingAs($owner)->get(route('projects.show', $project))->assertOk()
            ->assertSee(route('projects.facts.review', [$project, BusinessFact::first()]), false)
            ->assertSee('Business profile · Review in workspace');

        $this->post(route('projects.facts.review', [$project, BusinessFact::first()]), ['status' => 'confirmed'])->assertRedirect();
        $this->assertSame('resolved', collect(app(QuestionResolution::class)->build($project->fresh()))->firstWhere('type', 'source_fact_review')['status']);
    }

    public function test_source_access_question_can_only_resolve_by_owner_decision_and_missing_anchor_has_fallback(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'blocked-source@example.test', 'password' => Hash::make('password')]);
        $project = $owner->projects()->create([
            'owner_token' => hash('sha256', 'user:'.$owner->id), 'business_name' => 'Blocked Source Studio',
            'business_category' => 'professional', 'site_data' => ['services' => []],
        ]);
        $source = $project->evidence()->create([
            'kind' => 'link', 'label' => 'Social profile', 'url' => 'https://social.example.test/profile', 'content' => '',
            'status' => 'blocked', 'metadata' => ['message' => 'This source blocks automated access.'],
        ]);
        $question = collect(app(QuestionResolution::class)->build($project->fresh()))->firstWhere('type', 'source_access');
        $this->assertSame('pending', $question['status']);
        $this->assertSame($source->id, $question['evidence_ids'][0]);

        $this->actingAs($owner)->post(route('projects.questions.start', [$project, $question['id']]))
            ->assertRedirect(route('projects.show', $project).'#sources-research');
        $this->assertSame('in_progress', collect(app(QuestionResolution::class)->build($project->fresh()))->firstWhere('id', $question['id'])['status']);
        $this->post(route('projects.questions.resolve', [$project, $question['id']]))->assertRedirect(route('projects.show', $project));
        $this->assertSame('resolved', collect(app(QuestionResolution::class)->build($project->fresh()))->firstWhere('id', $question['id'])['status']);
        $this->get(route('projects.show', $project).'#not-a-workspace-anchor')->assertOk()->assertSee('That section is not available in this workspace yet.');
    }

    public function test_five_distinct_website_themes_preview_and_publish_with_the_saved_design(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'themes@example.test', 'password' => Hash::make('password')]);
        $project = $owner->projects()->create([
            'owner_token' => hash('sha256', 'user:'.$owner->id), 'business_name' => 'Theme Studio',
            'business_category' => 'beauty', 'slug' => 'theme-studio-premium', 'status' => 'published',
            'site_data' => [
                'theme' => 'modern_minimal', 'headline' => 'Owner supplied headline',
                'about' => 'Owner supplied business introduction.',
                'services' => [['name' => 'Owner supplied service', 'description' => 'Details supplied by the owner.']],
                'sections_enabled' => ['about', 'services', 'contact', 'custom-real-review'],
                'sections_order' => ['services', 'about', 'contact', 'custom-real-review'],
                'custom_sections' => [
                    ['id' => 'real-review', 'type' => 'testimonials', 'title' => 'A real review', 'content' => 'A genuine customer quote.', 'owner_confirmed' => true, 'visible' => true],
                    ['id' => 'empty-review', 'type' => 'testimonials', 'title' => 'Empty review', 'content' => '', 'owner_confirmed' => true, 'visible' => true],
                ],
                'contact' => [['label' => 'Phone', 'value' => '+91 99999 11111']],
            ],
        ]);
        $themes = [
            'luxury_editorial' => 'Luxury Editorial: warm paper',
            'modern_minimal' => 'Modern Minimal: bright',
            'premium_boutique' => 'Premium Boutique: midnight plum',
            'creative_contemporary' => 'Creative Contemporary: electric cobalt',
            'elegant_traditional' => 'Elegant Traditional: ceremonial ivory',
        ];
        $heroLayouts = [
            'luxury_editorial' => 'hero-editorial',
            'modern_minimal' => 'hero-modern-split',
            'premium_boutique' => 'hero-boutique-stage',
            'creative_contemporary' => 'class="hero ',
            'elegant_traditional' => 'hero-heritage',
        ];

        $this->actingAs($owner);
        $editor = $this->get(route('projects.show', $project))->assertOk()
            ->assertSee('Luxury Editorial')->assertSee('Modern Minimal')->assertSee('Premium Boutique')
            ->assertSee('Creative Contemporary')->assertSee('Elegant Traditional')
            ->assertDontSee('Move up')->assertDontSee('Move down');
        foreach (array_keys($themes) as $theme) {
            $storedBeforePreview = $project->fresh()->site_data['theme'];
            $this->get(route('projects.preview', $project).'?theme='.$theme)->assertOk()
                ->assertSee('class="theme-'.str_replace('_', '-', $theme).'"', false)
                ->assertSee($themes[$theme])->assertSee('@media(max-width:700px)', false)
                ->assertSee('/images/stock-fallback/beauty-studio.svg')
                ->assertSee('Owner supplied service')->assertSee('A genuine customer quote.')
                ->assertDontSee('Empty review');
            $this->get(route('projects.preview', $project).'?theme='.$theme)->assertSee($heroLayouts[$theme], false);
            $this->assertSame($storedBeforePreview, $project->fresh()->site_data['theme'], 'A preview choice must not save until the owner submits it.');

            $this->put(route('projects.theme', $project), ['theme' => $theme])->assertRedirect();
            $this->assertSame($theme, $project->fresh()->site_data['theme']);
            $savedPreview = $this->get(route('projects.preview', $project))->assertOk();
            $published = $this->get(route('public', $project->slug))->assertOk();
            $expectedClass = 'class="theme-'.str_replace('_', '-', $theme).'"';
            $savedPreview->assertSee($expectedClass, false);
            $published->assertSee($expectedClass, false)->assertSee($themes[$theme]);
            $published->assertSee('/images/stock-fallback/beauty-studio.svg');
        }
    }

    public function test_mehendi_business_gets_the_category_matched_fallback_in_private_and_public_pages(): void
    {
        config(['services.unsplash.access_key' => null]);
        $owner = User::create(['name' => 'Owner', 'email' => 'mehendi-fallback@example.test', 'password' => Hash::make('password')]);
        $project = $owner->projects()->create([
            'owner_token' => hash('sha256', 'user:'.$owner->id),
            'business_name' => 'Mehendi by Asha', 'business_category' => 'local_business',
            'business_description' => 'Bridal mehendi and intricate henna designs.',
            'slug' => 'mehendi-fallback-public', 'status' => 'published',
            'site_data' => ['theme' => 'luxury_editorial', 'headline' => 'Henna for celebrations'],
        ]);

        $preview = $this->actingAs($owner)->get(route('projects.preview', $project))->assertOk();
        $published = $this->get(route('public', $project->slug))->assertOk();

        $expectedImage = '/images/stock-fallback/mehendi-hands.svg';
        $preview->assertSee($expectedImage)->assertSee('Illustrative artwork');
        $published->assertSee($expectedImage)->assertSee('Illustrative artwork');
    }

    public function test_legacy_theme_values_keep_rendering_and_category_specific_content_uses_saved_data(): void
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'legacy-theme@example.test', 'password' => Hash::make('password')]);
        $project = $owner->projects()->create([
            'owner_token' => hash('sha256', 'user:'.$owner->id), 'business_name' => 'Restaurant Project',
            'business_category' => 'restaurant', 'slug' => 'restaurant-legacy-theme', 'status' => 'published',
            'site_data' => [
                'theme' => 'forest', 'services' => [['name' => 'Owner-confirmed menu item', 'description' => 'Menu detail provided by owner.']],
                'opening_hours' => [['value' => 'Hours provided by the owner.']], 'about' => 'Restaurant story provided by owner.',
            ],
        ]);

        $this->actingAs($owner)->get(route('projects.preview', $project))->assertOk()
            ->assertSee('class="theme-elegant-traditional"', false)->assertSee('Menu and offerings')
            ->assertSee('Owner-confirmed menu item')->assertSee('Opening hours');
        $this->get(route('public', $project->slug))->assertOk()->assertSee('class="theme-elegant-traditional"', false);
        $this->assertSame('forest', $project->fresh()->site_data['theme'], 'Rendering a legacy value must not rewrite stored project data.');
    }
}

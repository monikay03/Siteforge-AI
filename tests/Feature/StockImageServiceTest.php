<?php

namespace Tests\Feature;

use App\Models\Evidence;
use App\Models\Project;
use App\Services\StockImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class StockImageServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_stock_photos_use_category_queries_and_include_required_attribution(): void
    {
        config(['services.unsplash.access_key' => 'server-only-test-key']);
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/search/photos')) {
                return Http::response(['results' => [
                    [
                        'id' => 'photo-1',
                        'urls' => ['regular' => 'https://images.unsplash.com/photo-1'],
                        'links' => ['download_location' => 'https://api.unsplash.com/photos/photo-1/download', 'html' => 'https://unsplash.com/photos/photo-1'],
                        'user' => ['name' => 'Photo Maker', 'links' => ['html' => 'https://unsplash.com/@photomaker']],
                        'alt_description' => 'Henna design on hands',
                    ],
                ]]);
            }

            return Http::response(['url' => 'https://images.unsplash.com/photo-1'], 200);
        });

        $project = Project::create([
            'owner_token' => hash('sha256', Str::random(24)),
            'business_name' => 'Private Owner Name',
            'business_category' => 'beauty',
            'city' => 'Jaipur',
            'business_description' => 'Bridal mehendi artist. Private phone 9876543210 and owner email personal@example.test',
        ]);

        $result = app(StockImageService::class)->select($project);

        $this->assertSame('ready', $result['status']);
        $this->assertSame('hero', $result['images'][0]['role']);
        $this->assertSame('Illustrative stock photo: Henna design on hands', $result['images'][0]['alt']);
        $this->assertStringContainsString('utm_source=siteforge_ai', $result['images'][0]['photographer_url']);
        $this->assertStringContainsString('utm_medium=referral', $result['images'][0]['photo_url']);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/search/photos')
            && $request['query'] === 'bridal mehendi henna hands intricate traditional patterns'
            && $request['per_page'] === 7
            && $request['content_filter'] === 'high'
            && !str_contains($request['query'], 'Private Owner Name')
            && !str_contains($request['query'], '9876543210'));
        Http::assertSent(fn ($request) => str_contains($request->url(), '/photos/photo-1/download'));
        Http::assertSentCount(2);
    }

    public function test_owner_uploaded_photos_take_priority_without_contacting_stock_provider(): void
    {
        config(['services.unsplash.access_key' => 'server-only-test-key']);
        Http::fake();
        $project = Project::create([
            'owner_token' => hash('sha256', Str::random(24)),
            'business_name' => 'Owner Studio',
            'business_category' => 'beauty',
            'city' => 'Jaipur',
        ]);
        $project->evidence()->create([
            'kind' => 'upload', 'label' => 'bridal-work.jpg', 'content' => '', 'status' => 'image_saved',
            'metadata' => ['storage_path' => 'private-uploads/bridal-work.jpg'],
        ]);

        $result = app(StockImageService::class)->select($project);

        $this->assertSame('owner_photos_priority', $result['status']);
        $this->assertSame([], $result['images']);
        Http::assertNothingSent();
    }

    public function test_matching_image_selection_is_reused_without_new_api_calls(): void
    {
        config(['services.unsplash.access_key' => null]);
        Http::fake();
        $project = Project::create([
            'owner_token' => hash('sha256', Str::random(24)),
            'business_name' => 'Atelier',
            'business_category' => 'portfolio',
        ]);
        $service = app(StockImageService::class);
        $initial = $service->select($project);
        config(['services.unsplash.access_key' => 'server-only-test-key']);

        $reused = $service->select($project, [], [
            'images' => [['url' => 'https://images.unsplash.com/saved', 'alt' => 'Saved', 'photographer' => 'A', 'photographer_url' => 'https://unsplash.com/@a', 'photo_url' => 'https://unsplash.com/photos/a', 'role' => 'hero']],
            'context_hash' => $initial['context_hash'],
        ]);

        $this->assertSame('ready', $reused['status']);
        $this->assertSame('https://images.unsplash.com/saved', $reused['images'][0]['url']);
        Http::assertNothingSent();
    }

    public function test_stock_images_remain_disabled_without_an_api_key(): void
    {
        config(['services.unsplash.access_key' => null]);
        Http::fake();
        $project = Project::create([
            'owner_token' => hash('sha256', Str::random(24)),
            'business_name' => 'Mehendi Artist',
            'business_category' => 'local_business',
            'business_description' => 'Bridal henna patterns and festive mehendi.',
        ]);

        $result = app(StockImageService::class)->select($project);

        $this->assertSame('fallback', $result['status']);
        $this->assertStringContainsString('/images/stock-fallback/mehendi-hands.svg', $result['images'][0]['url']);
        $this->assertSame('curated_local', $result['images'][0]['source']);
        Http::assertNothingSent();
    }

    public function test_api_unavailable_uses_a_relevant_local_illustration(): void
    {
        config(['services.unsplash.access_key' => 'server-only-test-key']);
        Http::fake(['api.unsplash.com/search/photos*' => Http::response(['errors' => ['temporary outage']], 503)]);
        $project = new Project([
            'business_name' => 'Henna by Asha',
            'business_category' => 'local_business',
            'business_description' => 'Mehendi artist for bridal and festive occasions.',
        ]);

        $result = app(StockImageService::class)->select($project);

        $this->assertSame('fallback', $result['status']);
        $this->assertSame('unavailable', $result['provider_status']);
        $this->assertStringContainsString('/images/stock-fallback/mehendi-hands.svg', $result['images'][0]['url']);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/search/photos')
            && $request['query'] === 'bridal mehendi henna hands intricate traditional patterns');
        Http::assertSentCount(1);
    }
}

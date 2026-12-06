<?php

namespace App\Services;

use App\Models\Project;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class StockImageService
{
    private const API = 'https://api.unsplash.com';
    private const IMAGE_HOST = 'images.unsplash.com';
    public function configured(): bool
    {
        return filled(config('services.unsplash.access_key'));
    }

    public function fallbackForProject(Project $project): array
    {
        $context = $this->context($project, data_get($project->site_data, 'services', []));
        $contextHash = hash('sha256', json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $this->fallbackSelection($project, $context, $contextHash, 'fallback');
    }

    /** @return array{images: array<int, array<string, string>>, context_hash: string, status: string} */
    public function select(Project $project, array $services = [], array $existing = [], bool $force = false): array
    {
        $context = $this->context($project, $services);
        $sections = data_get($project->site_data, 'sections_enabled');
        $galleryEnabled = !is_array($sections) || in_array('gallery', $sections, true);
        $visualBusiness = in_array('mehendi', $context['signals'], true)
            || in_array('photography', $context['signals'], true)
            || in_array('salon', $context['signals'], true)
            || in_array('cafe', $context['signals'], true)
            || in_array($context['category'], ['beauty', 'restaurant', 'portfolio'], true);
        $targetCount = 1 + ($galleryEnabled ? ($context['category'] === 'restaurant' ? 4 : ($visualBusiness ? 6 : 4)) : 0);
        $context['target_count'] = $targetCount;
        $contextHash = hash('sha256', json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $cachedImages = is_array($existing['images'] ?? null) ? $existing['images'] : [];

        $hasOwnerImages = $project->exists && $project->evidence()->where('kind', 'upload')->where('status', 'image_saved')->exists();
        if ($hasOwnerImages) {
            return ['images' => [], 'context_hash' => $contextHash, 'status' => 'owner_photos_priority'];
        }

        if (!$force && ($existing['context_hash'] ?? null) === $contextHash && $cachedImages !== []) {
            return ['images' => $cachedImages, 'context_hash' => $contextHash, 'status' => 'ready'];
        }

        if (!$this->configured()) {
            return $this->fallbackSelection($project, $context, $contextHash, 'not_configured');
        }

        $query = $this->queryFor($project, $context);
        if (!$query) {
            return $this->fallbackSelection($project, $context, $contextHash, 'no_relevant_query');
        }

        try {
            $response = $this->api()->get(self::API.'/search/photos', [
                'query' => $query,
                'per_page' => $targetCount,
                'order_by' => 'relevant',
                'content_filter' => 'high',
                'orientation' => 'landscape',
            ]);
            if (!$response->successful()) {
                $providerStatus = $response->status() === 429 ? 'rate_limited' : 'unavailable';
                Log::warning('Unsplash photo search failed; using a local category fallback when available.', [
                    'http_status' => $response->status(),
                    'project_id' => $project->getKey(),
                ]);
                return $this->fallbackSelection($project, $context, $contextHash, $providerStatus);
            }

            $images = [];
            $results = $response->json('results', []);
            if (!is_array($results)) return $this->fallbackSelection($project, $context, $contextHash, 'no_results');
            $seenIds = [];
            foreach ($results as $photo) {
                if (!is_array($photo) || count($images) >= $targetCount) continue;
                $imageUrl = $this->safeImageUrl(data_get($photo, 'urls.regular'));
                $downloadUrl = $this->safeApiUrl(data_get($photo, 'links.download_location'));
                $photographer = trim((string) data_get($photo, 'user.name'));
                $photographerUrl = $this->withAttribution($this->safeUnsplashUrl(data_get($photo, 'user.links.html')));
                $photoUrl = $this->withAttribution($this->safeUnsplashUrl(data_get($photo, 'links.html')));
                if (!$imageUrl || !$downloadUrl || $photographer === '' || !$photographerUrl || !$photoUrl) continue;
                $photoId = (string) data_get($photo, 'id');
                if ($photoId === '' || in_array($photoId, $seenIds, true) || collect($images)->contains(fn ($selected) => $selected['url'] === $imageUrl)) continue;

                // Unsplash requires this tracking call when an API photo is selected for display.
                $tracked = $this->api()->get($downloadUrl);
                if (!$tracked->successful()) continue;

                $alt = trim((string) (data_get($photo, 'alt_description') ?: data_get($photo, 'description') ?: $query));
                $images[] = [
                    'id' => $photoId,
                    'url' => $imageUrl,
                    'alt' => 'Illustrative stock photo: '.$alt,
                    'photographer' => mb_substr($photographer, 0, 120),
                    'photographer_url' => $photographerUrl,
                    'photo_url' => $photoUrl,
                    'role' => count($images) === 0 ? 'hero' : 'gallery',
                ];
                $seenIds[] = $photoId;
            }

            return $images
                ? ['images' => $images, 'context_hash' => $contextHash, 'status' => 'ready']
                : $this->fallbackSelection($project, $context, $contextHash, 'no_results');
        } catch (\Throwable $exception) {
            // Stock imagery is an optional enhancement; an API response must never block copy generation.
            Log::warning('Unsplash photo lookup failed; using a local category fallback when available.', [
                'exception' => $exception::class,
                'project_id' => $project->getKey(),
            ]);
            return $this->fallbackSelection($project, $context, $contextHash, 'unavailable');
        }
    }

    private function api()
    {
        return Http::withHeaders([
            'Authorization' => 'Client-ID '.config('services.unsplash.access_key'),
            'Accept-Version' => 'v1',
            'Accept' => 'application/json',
        ])->timeout(10);
    }

    private function context(Project $project, array $services): array
    {
        $safeText = implode(' ', array_filter([
            $project->business_name,
            $project->business_category,
            $project->business_description,
            $project->design_styles,
            ...collect($services)->flatMap(fn ($service) => is_array($service) ? [$service['name'] ?? '', $service['description'] ?? ''] : [$service])->all(),
        ]));
        $signals = [];
        foreach ([
            'mehendi' => ['mehendi', 'mehndi', 'henna'],
            'salon' => ['salon', 'hairstyle', 'hair styling', 'spa', 'skincare'],
            'photography' => ['photographer', 'photography', 'portrait', 'wedding photo', 'event photo'],
            'bridal' => ['bridal', 'wedding'],
            'cafe' => ['cafe', 'coffee', 'bakery'],
            'florist' => ['florist', 'flower shop', 'floral'],
            'fitness' => ['fitness', 'gym', 'yoga'],
            'automotive' => ['automotive', 'mechanic', 'auto repair'],
            'education' => ['education', 'classroom', 'training'],
            'retail' => ['retail', 'boutique', 'product shop'],
        ] as $signal => $terms) {
            foreach ($terms as $term) {
                if (str_contains(mb_strtolower($safeText), $term)) {
                    $signals[] = $signal;
                    break;
                }
            }
        }

        return ['category' => $project->business_category ?: 'local_business', 'signals' => array_values(array_unique($signals))];
    }

    private function fallbackSelection(Project $project, array $context, string $contextHash, string $providerStatus): array
    {
        $path = $this->fallbackPath($context);
        if (!$path) {
            return ['images' => [], 'context_hash' => $contextHash, 'status' => $providerStatus];
        }

        $url = asset($path);
        return [
            'images' => [[
                'id' => 'siteforge-fallback-'.$context['category'].'-'.implode('-', $context['signals']),
                'url' => $url,
                'alt' => 'Illustrative artwork for '.($context['signals'][0] ?? $context['category']).' businesses. This image is not a photo of '.$project->business_name.'.',
                'role' => 'hero',
                'source' => 'curated_local',
                'credit' => 'Illustrative artwork · SiteForge AI',
            ]],
            'context_hash' => $contextHash,
            'status' => 'fallback',
            'provider_status' => $providerStatus,
        ];
    }

    private function fallbackPath(array $context): ?string
    {
        $signals = $context['signals'];
        if (in_array('mehendi', $signals, true)) return 'images/stock-fallback/mehendi-hands.svg';
        if (in_array('photography', $signals, true) || $context['category'] === 'portfolio') return 'images/stock-fallback/photography.svg';
        if (in_array('salon', $signals, true) || $context['category'] === 'beauty') return 'images/stock-fallback/beauty-studio.svg';
        if (in_array('cafe', $signals, true) || $context['category'] === 'restaurant') return 'images/stock-fallback/restaurant.svg';
        if (in_array('fitness', $signals, true)) return 'images/stock-fallback/fitness.svg';
        if (in_array('automotive', $signals, true)) return 'images/stock-fallback/automotive.svg';
        if (in_array('education', $signals, true) || $context['category'] === 'educational') return 'images/stock-fallback/education.svg';
        if (in_array('retail', $signals, true) || $context['category'] === 'retail') return 'images/stock-fallback/boutique.svg';
        if ($context['category'] === 'professional') return 'images/stock-fallback/workspace.svg';
        if (in_array('florist', $signals, true)) return 'images/stock-fallback/florist.svg';
        return $context['category'] === 'local_business' ? 'images/stock-fallback/local-business.svg' : null;
    }

    private function queryFor(Project $project, array $context): ?string
    {
        $signals = $context['signals'];
        $category = $context['category'];

        if (in_array('mehendi', $signals, true)) return 'bridal mehendi henna hands intricate traditional patterns';
        if (in_array('salon', $signals, true)) return 'premium salon interior hairstyling beauty treatment';
        if (in_array('photography', $signals, true)) return in_array('bridal', $signals, true) ? 'wedding photographer editorial portfolio' : 'professional portrait event photography portfolio';
        if (in_array('cafe', $signals, true)) return 'artisan cafe coffee bakery interior';
        if (in_array('florist', $signals, true)) return 'florist flower shop floral arrangement';
        if (in_array('fitness', $signals, true)) return 'modern fitness studio yoga class';
        if (in_array('automotive', $signals, true)) return 'professional auto repair garage mechanic';

        return match ($category) {
            'beauty' => 'beauty studio makeup skincare treatment',
            'restaurant' => 'restaurant plated food dining experience interior',
            'portfolio' => 'creative professional portfolio studio work',
            'professional' => 'consulting office workspace business meeting',
            'educational' => 'modern classroom learning education training',
            'retail' => 'boutique retail product display',
            default => null,
        };
    }

    private function safeImageUrl(mixed $url): ?string
    {
        return is_string($url) && parse_url($url, PHP_URL_SCHEME) === 'https' && parse_url($url, PHP_URL_HOST) === self::IMAGE_HOST ? $url : null;
    }

    private function safeApiUrl(mixed $url): ?string
    {
        if (!is_string($url) || parse_url($url, PHP_URL_SCHEME) !== 'https' || parse_url($url, PHP_URL_HOST) !== 'api.unsplash.com') return null;
        $path = parse_url($url, PHP_URL_PATH) ?: '';
        return preg_match('#^/photos/[a-zA-Z0-9_-]+/download$#', $path) ? $url : null;
    }

    private function safeUnsplashUrl(mixed $url): ?string
    {
        if (!is_string($url) || parse_url($url, PHP_URL_SCHEME) !== 'https' || !in_array(parse_url($url, PHP_URL_HOST), ['unsplash.com', 'www.unsplash.com'], true)) return null;
        return $url;
    }

    private function withAttribution(?string $url): ?string
    {
        if (!$url) return null;
        return $url.(str_contains($url, '?') ? '&' : '?').'utm_source=siteforge_ai&utm_medium=referral';
    }
}

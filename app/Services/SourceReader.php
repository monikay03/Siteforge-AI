<?php

namespace App\Services;

use App\Models\Project;
use Illuminate\Support\Facades\Http;

class SourceReader
{
    private const MAX_BYTES = 1_000_000;

    public function research(Project $project): array
    {
        $links = array_values(array_unique(array_filter($project->sources ?? [])));
        $read = 0;
        foreach (array_slice($links, 0, 12) as $url) {
            $this->readUrl($project, $url);
            $read++;
        }

        $candidates = $this->search($project);

        return ['links' => $read, 'candidates' => $candidates];
    }

    public function readConfirmedCandidates(Project $project, array $urls): int
    {
        $read = 0;
        foreach (array_values(array_unique(array_filter($urls))) as $url) {
            $this->readUrl($project, $url);
            $read++;
        }

        return $read;
    }

    private function readUrl(Project $project, string $url): void
    {
        if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            $this->saveLink($project, $url, 'Invalid source link', '', 'blocked', ['message' => 'Enter a complete HTTP or HTTPS link.']);
            return;
        }

        $host = strtolower(rtrim((string) parse_url($url, PHP_URL_HOST), '.'));
        $port = parse_url($url, PHP_URL_PORT);
        if (parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null || ($port !== null && !in_array($port, [80, 443], true))) {
            $this->saveLink($project, $url, $host, '', 'blocked', ['message' => 'Credentials or non-standard ports are not allowed in source links.']);
            return;
        }
        if (!$this->isPublicHost($host)) {
            $this->saveLink($project, $url, $host, '', 'blocked', ['message' => 'This address is not publicly accessible from the research service.']);
            return;
        }

        try {
            $response = Http::connectTimeout(5)->timeout(15)
                ->withOptions(['allow_redirects' => false, 'stream' => true, 'verify' => true])
                ->withHeaders(['User-Agent' => 'SiteForgeAI/1.0 (+owner-submitted source reader)'])
                ->get($url);

            if ($response->redirect()) {
                $this->saveLink($project, $url, $host, '', 'blocked', ['message' => 'This source redirects. Paste its destination URL directly so it can be reviewed safely.']);
                return;
            }
            if (!$response->successful()) {
                $message = in_array($response->status(), [401, 403, 429], true)
                    ? 'This site blocks automated reading. Add the relevant details manually or upload a file.'
                    : 'The source returned HTTP '.$response->status().'. Review it manually or upload a file.';
                $this->saveLink($project, $url, $host, '', 'blocked', ['message' => $message, 'http_status' => $response->status()]);
                return;
            }

            $contentType = strtolower((string) $response->header('Content-Type'));
            $allowed = str_contains($contentType, 'text/html') || str_contains($contentType, 'text/plain')
                || str_contains($contentType, 'application/xhtml+xml') || str_contains($contentType, 'application/pdf');
            if (!$allowed) {
                $this->saveLink($project, $url, $host, '', 'unsupported', ['message' => 'This link is not a readable HTML, text, or PDF document.', 'content_type' => $contentType]);
                return;
            }

            $stream = $response->toPsrResponse()->getBody();
            $bytes = '';
            while (!$stream->eof() && strlen($bytes) < self::MAX_BYTES) {
                $bytes .= $stream->read(min(65536, self::MAX_BYTES - strlen($bytes)));
            }

            if (str_contains($contentType, 'application/pdf')) {
                $content = (new \Smalot\PdfParser\Parser())->parseContent($bytes)->getText();
                $title = basename((string) parse_url($url, PHP_URL_PATH)) ?: $host;
            } else {
                preg_match('/<title[^>]*>(.*?)<\/title>/is', $bytes, $titleMatch);
                $title = trim(html_entity_decode($titleMatch[1] ?? $host, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $plain = preg_replace('/<(script|style|nav|footer|header)[^>]*>.*?<\/\1>/is', ' ', $bytes);
                $plain = preg_replace('/<(?:br|\/p|\/div|\/li|\/h[1-6]|\/tr|\/section|\/article)[^>]*>/i', "\n", $plain);
                $content = html_entity_decode(strip_tags($plain), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
            $content = preg_replace('/[^\S\r\n]+/u', ' ', str_replace(["\r\n", "\r"], "\n", $content));
            $content = trim(preg_replace('/\n{3,}/', "\n\n", $content));
            $content = mb_substr($content, 0, 20000);
            if (trim($content) === '') {
                $this->saveLink($project, $url, $title, '', 'blocked', ['message' => 'The page did not expose readable text. Add its details manually or upload a file.', 'content_type' => $contentType]);
                return;
            }

            $this->saveLink($project, $url, $title, $content, 'ready', [
                'content_type' => $contentType,
                'truncated' => strlen($bytes) >= self::MAX_BYTES,
            ]);
        } catch (\Throwable $exception) {
            $this->saveLink($project, $url, $host, '', 'blocked', ['message' => 'The source could not be read. It may block automated access; add details manually or upload a file.']);
        }
    }

    private function isPublicHost(string $host): bool
    {
        if ($host === '' || in_array($host, ['localhost', 'localhost.localdomain'], true)
            || preg_match('/\.(local|internal|localhost|test)$/i', $host)) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        $ips = gethostbynamel($host) ?: [];
        foreach (dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (!empty($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        if ($ips === []) {
            return false;
        }

        foreach (array_unique($ips) as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
        }

        return true;
    }

    private function saveLink(Project $project, string $url, string $label, string $content, string $status, array $metadata): void
    {
        $evidence = $project->evidence()->where('kind', 'link')->where('url', $url)->first();
        if ($evidence) {
            if ($evidence->content !== $content || $evidence->status !== $status) {
                $evidence->businessFacts()->whereNotIn('status', ['superseded'])->update(['status' => 'superseded']);
            }
            $evidence->update(compact('label', 'content', 'status', 'metadata'));
            return;
        }

        $project->evidence()->create(['kind' => 'link', 'url' => $url, 'label' => $label, 'content' => $content, 'status' => $status, 'metadata' => $metadata]);
    }

    private function search(Project $project): int
    {
        $key = config('services.search.key');
        $engineId = config('services.search.engine_id');
        if (!$key || !$engineId) {
            $this->saveSearchStatus($project, 'search_unavailable', 'Configure Google Programmable Search credentials to enable web research.');
            return 0;
        }

        try {
            $response = Http::timeout(10)->get('https://www.googleapis.com/customsearch/v1', [
                'key' => $key,
                'cx' => $engineId,
                'q' => '"'.$project->business_name.'" '.($project->city ?? ''),
            ])->throw();

            $count = 0;
            foreach (($response->json('items') ?? []) as $item) {
                $url = $item['link'] ?? '';
                if (!$url || !filter_var($url, FILTER_VALIDATE_URL)) {
                    continue;
                }
                $candidate = $project->evidence()->where('kind', 'search_result')->where('url', $url)->first();
                $attributes = ['label' => mb_substr($item['title'] ?? 'Search candidate', 0, 255), 'content' => mb_substr($item['snippet'] ?? '', 0, 2000), 'metadata' => ['source' => 'Google Programmable Search']];
                if ($candidate) {
                    if ($candidate->status === 'needs_confirmation') {
                        $candidate->update($attributes);
                    }
                } else {
                    $project->evidence()->create($attributes + ['kind' => 'search_result', 'url' => $url, 'status' => 'needs_confirmation']);
                }
                $count++;
            }

            $this->saveSearchStatus($project, 'ready', $count.' candidate results found. Each result needs owner confirmation.');
            return $count;
        } catch (\Throwable $exception) {
            $this->saveSearchStatus($project, 'blocked', 'Web search could not be completed. Check the configured search credentials.');
            return 0;
        }
    }

    private function saveSearchStatus(Project $project, string $status, string $message): void
    {
        $project->evidence()->updateOrCreate(
            ['kind' => 'search_status', 'label' => 'Web research'],
            ['url' => null, 'content' => $message, 'status' => $status, 'metadata' => ['message' => $message]]
        );
    }
}

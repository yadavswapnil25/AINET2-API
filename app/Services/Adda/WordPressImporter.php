<?php

namespace App\Services\Adda;

use App\Models\Blog;
use DOMElement;
use DOMXPath;
use finfo;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use SimpleXMLElement;
use Throwable;

/**
 * Copies articles from a WordPress blog (or one category of it) into AINET Adda.
 *
 * The list of articles comes from the blog's RSS feed. Feeds often carry only
 * the opening lines, so the full text is read from each article's own page.
 * Every image is downloaded to this server and links to other websites are
 * removed (their text stays), so the copy does not depend on or point to them.
 * Articles already imported (same source address) are skipped, so running the
 * import again only brings in new articles.
 */
class WordPressImporter
{
    private const MAX_FEED_PAGES = 50;
    private const MAX_IMAGE_BYTES = 10 * 1024 * 1024;
    private const USER_AGENT = 'Mozilla/5.0 (compatible; AINET-Adda-Importer/1.0)';
    private const IMAGE_TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];

    /** Image URL (without query) => stored path, so a picture used twice is downloaded once. */
    private array $downloaded = [];

    /** Host => true once it is known to be a public address. */
    private array $checkedHosts = [];

    public function __construct(private HtmlSanitizer $sanitizer)
    {
    }

    /**
     * @return array{feed_url: string, found: int, imported: array, skipped: array, failed: array}
     */
    public function import(string $url, string $status = Blog::STATUS_PUBLISHED, ?int $limit = null): array
    {
        $feedUrl = $this->feedUrl($url);
        $items = $this->readFeed($feedUrl);
        $report = ['feed_url' => $feedUrl, 'found' => count($items), 'imported' => [], 'skipped' => [], 'failed' => []];

        foreach ($items as $item) {
            if ($limit !== null && count($report['imported']) >= $limit) {
                break;
            }
            if (Blog::where('source_url', $item['link'])->exists()) {
                $report['skipped'][] = ['title' => $item['title'], 'reason' => 'Already imported'];
                continue;
            }

            try {
                $blog = $this->importItem($item, $status);
                $report['imported'][] = ['id' => $blog->id, 'title' => $blog->title, 'slug' => $blog->slug];
            } catch (Throwable $e) {
                report($e);
                $report['failed'][] = ['title' => $item['title'], 'reason' => $e->getMessage()];
            }
        }

        return $report;
    }

    /**
     * Accepts a blog, category or feed address and returns the feed address.
     */
    private function feedUrl(string $url): string
    {
        $url = trim($url);
        if (! preg_match('#^https?://#i', $url)) {
            $url = 'https://' . $url;
        }

        $parts = parse_url($url);
        if (! $parts || empty($parts['host'])) {
            throw new InvalidArgumentException('Enter a valid blog address, e.g. https://example.com/category/articles/');
        }
        $this->assertPublicHost($parts['host']);

        $path = $parts['path'] ?? '/';
        if (! preg_match('#/feed/?$#i', $path)) {
            $path = rtrim($path, '/') . '/feed/';
        }

        return strtolower($parts['scheme']) . '://' . $parts['host']
            . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . $path
            . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    /**
     * Every entry in the feed, newest first, following its pages (?paged=2, 3, ...).
     */
    private function readFeed(string $feedUrl): array
    {
        $items = [];

        for ($page = 1; $page <= self::MAX_FEED_PAGES; $page++) {
            $pageUrl = $page === 1 ? $feedUrl : $feedUrl . (str_contains($feedUrl, '?') ? '&' : '?') . 'paged=' . $page;
            $response = $this->get($pageUrl);

            if (! $response->successful()) {
                if ($page === 1) {
                    throw new RuntimeException("The blog's feed could not be loaded (HTTP {$response->status()}). Check the address.");
                }
                break; // WordPress answers 404 after the last page.
            }

            $xml = $this->parseXml($response->body());
            if (! $xml || ! isset($xml->channel)) {
                if ($page === 1) {
                    throw new RuntimeException('That address did not return a WordPress feed. Use the address of a WordPress blog or category.');
                }
                break;
            }

            $namespaces = $xml->getNamespaces(true);
            $before = count($items);

            foreach ($xml->channel->item as $entry) {
                $link = trim((string) $entry->link);
                if ($link === '' || isset($items[$link])) {
                    continue;
                }

                $categories = [];
                foreach ($entry->category as $category) {
                    $name = $this->decode((string) $category);
                    if ($name !== '' && ! in_array($name, $categories, true)) {
                        $categories[] = $name;
                    }
                }

                $dc = $entry->children($namespaces['dc'] ?? 'http://purl.org/dc/elements/1.1/');
                $content = $entry->children($namespaces['content'] ?? 'http://purl.org/rss/1.0/modules/content/');
                $date = (string) $entry->pubDate;

                $items[$link] = [
                    'link' => $link,
                    'title' => $this->decode((string) $entry->title),
                    'author' => $this->decode((string) $dc->creator) ?: null,
                    'published_at' => $date !== '' ? Carbon::parse($date) : null,
                    'categories' => $categories,
                    'description' => (string) $entry->description,
                    'content' => isset($content->encoded) ? (string) $content->encoded : '',
                ];
            }

            if (count($items) === $before) {
                break;
            }
        }

        return array_values($items);
    }

    private function importItem(array $item, string $status): Blog
    {
        $title = Str::limit($item['title'], 250, '') ?: 'Untitled';
        $html = $item['content'];
        $thumbnail = null;

        // A feed with only an excerpt: read the full text from the article page.
        if (HtmlSanitizer::plainText($html) === '') {
            ['content' => $html, 'thumbnail' => $thumbnail] = $this->readArticlePage($item['link']);
        }
        if ($html === null || (HtmlSanitizer::plainText($html) === '' && ! str_contains($html, '<img'))) {
            throw new RuntimeException('No article text was found on the article page.');
        }

        $slug = Blog::uniqueSlug($title);
        $folder = 'blogs/imported/' . $slug;

        try {
            $content = $this->sanitizer->sanitize($this->localise($html, $item['link'], $folder));
            if (HtmlSanitizer::plainText($content) === '' && ! str_contains($content, '<img')) {
                throw new RuntimeException('The article text was empty after clean-up.');
            }

            $featured = $thumbnail ? $this->downloadImage($this->absoluteUrl($thumbnail, $item['link']), $folder) : null;
            if (! $featured && preg_match('#<img[^>]+src="/storage/([^"]+)"#i', $content, $m)) {
                $featured = $m[1];
            }

            // WordPress lists the post's category first, then its tags.
            $categories = $item['categories'];
            $category = array_shift($categories);

            $excerpt = HtmlSanitizer::plainText($item['description']);
            $excerpt = trim(preg_replace('/(\[(…|&hellip;|\.\.\.)\]|Continue reading.*)$/u', '', $excerpt));

            return Blog::create([
                'title' => $title,
                'slug' => $slug,
                'excerpt' => $excerpt !== '' ? Str::limit($excerpt, 240) : Blog::excerptFrom($title, $content),
                'content' => $content,
                'featured_image' => $featured,
                'author_name' => $item['author'],
                'status' => $status,
                'published_at' => $item['published_at'] ?? now(),
                'category' => $category ? Str::limit($category, 100, '') : null,
                'tags' => $categories ? array_slice($categories, 0, 15) : null,
                'source_url' => $item['link'],
            ]);
        } catch (Throwable $e) {
            Storage::disk('public')->deleteDirectory($folder);
            throw $e;
        }
    }

    /**
     * The article body (without sharing buttons, likes and related posts) and its featured image.
     *
     * @return array{content: ?string, thumbnail: ?string}
     */
    private function readArticlePage(string $url): array
    {
        $response = $this->get($url);
        if (! $response->successful()) {
            throw new RuntimeException("The article page could not be loaded (HTTP {$response->status()}).");
        }

        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $response->body(), LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new DOMXPath($doc);

        $body = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " entry-content ")]')->item(0)
            ?? $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " post-content ")]')->item(0)
            ?? $xpath->query('//article')->item(0);

        if (! $body) {
            return ['content' => null, 'thumbnail' => null];
        }

        $extras = './/*[@id="jp-post-flair"] | .//*[contains(@class, "sharedaddy")] | .//*[contains(@class, "jp-relatedposts")]'
            . ' | .//*[contains(@class, "wpcnt")] | .//*[contains(@class, "wpl-likebox")] | .//*[contains(@class, "wp-block-jetpack")]';
        foreach ($xpath->query($extras, $body) as $node) {
            $node->parentNode?->removeChild($node);
        }

        $html = '';
        foreach ($body->childNodes as $child) {
            $html .= $doc->saveHTML($child);
        }

        $thumb = $xpath->query('//*[contains(@class, "post-thumbnail")]//img')->item(0);
        $thumbUrl = $thumb instanceof DOMElement ? ($thumb->getAttribute('data-orig-file') ?: $thumb->getAttribute('src')) : '';

        return ['content' => $html, 'thumbnail' => $thumbUrl ?: null];
    }

    /**
     * Download every image to $folder and point the text at the copies; take
     * out links to other websites.
     */
    private function localise(string $html, string $pageUrl, string $folder): string
    {
        $doc = HtmlSanitizer::loadFragment($html);
        $xpath = new DOMXPath($doc);
        $root = $xpath->query('//div[@id="__adda_root"]')->item(0);

        foreach (iterator_to_array($xpath->query('.//img', $root)) as $img) {
            if (! $img instanceof DOMElement) {
                continue;
            }
            $src = $img->getAttribute('src') ?: $img->getAttribute('data-orig-file');
            $path = $src !== '' ? $this->downloadImage($this->absoluteUrl($src, $pageUrl), $folder) : null;

            if (! $path) {
                // Never hot-link the other site: an image that cannot be copied is left out.
                $img->parentNode->removeChild($img);
                continue;
            }
            $img->setAttribute('src', '/storage/' . $path);
        }

        // The copy must not send readers to other websites (the source blog or any
        // other), so links to web pages come out and their text stays.
        foreach (iterator_to_array($xpath->query('.//a', $root)) as $link) {
            if (! $link instanceof DOMElement) {
                continue;
            }
            $href = $this->absoluteUrl($link->getAttribute('href'), $pageUrl) ?? '';

            if ($href === '' || preg_match('#^https?://#i', $href)) {
                while ($link->firstChild) {
                    $link->parentNode->insertBefore($link->firstChild, $link);
                }
                $link->parentNode->removeChild($link);
            }
        }

        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }

        return $out;
    }

    /**
     * Save the image under $folder on the public disk; null when it cannot be
     * fetched or is not a JPEG, PNG, GIF or WebP picture.
     */
    private function downloadImage(?string $url, string $folder): ?string
    {
        if (! $url || ! preg_match('#^https?://#i', $url)) {
            return null;
        }

        $key = strtok($url, '?');
        if (isset($this->downloaded[$key])) {
            return $this->downloaded[$key];
        }

        try {
            $response = $this->get($url);
        } catch (Throwable) {
            return null;
        }

        $body = $response->successful() ? $response->body() : '';
        if ($body === '' || strlen($body) > self::MAX_IMAGE_BYTES) {
            return null;
        }

        $extension = self::IMAGE_TYPES[(new finfo(FILEINFO_MIME_TYPE))->buffer($body)] ?? null;
        if (! $extension) {
            return null;
        }

        $name = Str::limit(Str::slug(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_FILENAME)), 60, '') ?: 'image';
        $path = $folder . '/' . $name . '-' . substr(sha1($url), 0, 8) . '.' . $extension;
        Storage::disk('public')->put($path, $body);

        return $this->downloaded[$key] = $path;
    }

    private function get(string $url): Response
    {
        $this->assertPublicHost((string) parse_url($url, PHP_URL_HOST));

        return Http::withHeaders(['User-Agent' => self::USER_AGENT])
            ->connectTimeout(10)
            ->timeout(30)
            ->withOptions(['allow_redirects' => [
                'max' => 5,
                'protocols' => ['http', 'https'],
                'on_redirect' => fn ($request, $response, $uri) => $this->assertPublicHost($uri->getHost()),
            ]])
            ->get($url);
    }

    /**
     * Only fetch from public internet addresses, never from this server or the
     * private network it sits on.
     */
    private function assertPublicHost(string $host): void
    {
        $host = strtolower(trim($host, '[]'));
        if (isset($this->checkedHosts[$host])) {
            return;
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        if ($host === '' || ! $ips) {
            throw new InvalidArgumentException("Could not find the website {$host}.");
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new InvalidArgumentException("Importing from {$host} is not allowed.");
            }
        }

        $this->checkedHosts[$host] = true;
    }

    private function absoluteUrl(?string $url, string $base): ?string
    {
        $url = trim((string) $url);
        if ($url === '' || str_starts_with($url, '#') || preg_match('#^(mailto|tel|javascript|data):#i', $url)) {
            return $url === '' ? null : $url;
        }
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }
        if (str_starts_with($url, '//')) {
            return 'https:' . $url;
        }

        $parts = parse_url($base);
        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (str_starts_with($url, '/')) {
            return $origin . $url;
        }

        $dir = preg_replace('#/[^/]*$#', '/', $parts['path'] ?? '/');

        return $origin . $dir . $url;
    }

    private function parseXml(string $body): ?SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NOCDATA | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $xml ?: null;
    }

    private function decode(string $text): string
    {
        return trim(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}

<?php

namespace App\Models;

use App\Services\Adda\HtmlSanitizer;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * An AINET Adda post (the "Blogs" section of the website).
 *
 * Images are stored on the public disk. Inside `content` they are saved as
 * root-relative "/storage/..." URLs and made absolute when the post is sent
 * out, so the HTML keeps working if the API moves to another domain.
 */
class Blog extends Model
{
    use HasFactory;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_PUBLISHED = 'published';
    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_PUBLISHED];

    protected $fillable = [
        'title',
        'slug',
        'excerpt',
        'content',
        'featured_image',
        'author_name',
        'author_id',
        'status',
        'published_at',
        'tags',
        'category',
        'meta_title',
        'meta_description',
        'is_featured',
        'sort_order',
        'views_count',
        'source_url',
    ];

    protected $casts = [
        'published_at' => 'datetime',
        'is_featured' => 'boolean',
        'views_count' => 'integer',
        'sort_order' => 'integer',
        'tags' => 'array',
    ];

    public function author()
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /**
     * Live on the website: published, and not dated in the future.
     */
    public function scopePublished($query)
    {
        return $query->where('status', self::STATUS_PUBLISHED)
            ->where(fn ($q) => $q->whereNull('published_at')->orWhere('published_at', '<=', now()));
    }

    public function scopeFeatured($query)
    {
        return $query->where('is_featured', true);
    }

    public function scopeSearch($query, string $search)
    {
        return $query->where(function ($q) use ($search) {
            $q->where('title', 'LIKE', "%{$search}%")
                ->orWhere('excerpt', 'LIKE', "%{$search}%")
                ->orWhere('author_name', 'LIKE', "%{$search}%")
                ->orWhere('content', 'LIKE', "%{$search}%");
        });
    }

    /**
     * A URL-safe slug for $title that no other post uses.
     */
    public static function uniqueSlug(string $title, ?int $ignoreId = null): string
    {
        $base = Str::limit(Str::slug($title), 200, '') ?: 'post';
        $slug = $base;

        for ($i = 2; static::where('slug', $slug)->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }

    /**
     * Public URL of the featured image, or null when there is none or the
     * file is missing (several old posts point at files that never came over).
     */
    public function featuredImageUrl(): ?string
    {
        $path = $this->featured_image;
        if (! $path) {
            return null;
        }
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }

        return Storage::disk('public')->exists($path) ? url('storage/' . ltrim($path, '/')) : null;
    }

    /**
     * [width, height] of the stored featured image, or [null, null]. The website
     * uses it to show small pictures (book covers) whole instead of stretched.
     */
    public function featuredImageSize(): array
    {
        $path = $this->featured_image;
        if (! $path || preg_match('#^https?://#i', $path) || ! Storage::disk('public')->exists($path)) {
            return [null, null];
        }

        $size = @getimagesize(Storage::disk('public')->path($path));

        return $size ? [$size[0], $size[1]] : [null, null];
    }

    /**
     * Sanitised HTML with absolute image/link URLs, ready for the website and the editor.
     */
    public function contentForDisplay(): string
    {
        $html = app(HtmlSanitizer::class)->sanitize($this->content);

        return preg_replace('#(\s(?:src|href)=")/storage/#i', '$1' . url('storage') . '/', $html);
    }

    /**
     * Undo contentForDisplay(): store this API's own storage URLs as "/storage/...".
     */
    public static function relativiseStorageUrls(string $html): string
    {
        $prefixes = array_unique([url('storage'), rtrim((string) config('app.url'), '/') . '/storage']);

        foreach ($prefixes as $prefix) {
            $html = preg_replace('#(\s(?:src|href)=")' . preg_quote($prefix, '#') . '/#i', '$1/storage/', $html);
        }

        return $html;
    }

    /**
     * A short summary from the article text, without the title when the text
     * starts by repeating it (common in the old posts).
     */
    public static function excerptFrom(?string $title, ?string $html, int $length = 240): ?string
    {
        $text = HtmlSanitizer::plainText($html);
        $title = trim((string) $title);

        if ($title !== '' && mb_stripos($text, $title) === 0) {
            $text = preg_replace('/^[\s:\-–—]+/u', '', mb_substr($text, mb_strlen($title)));
        }

        return $text !== '' ? Str::limit($text, $length) : null;
    }

    public function readingMinutes(): int
    {
        $words = str_word_count(HtmlSanitizer::plainText($this->content));

        return max(1, (int) ceil($words / 200));
    }

    /**
     * Published and dated in the future: goes live on its own at published_at.
     */
    public function isScheduled(): bool
    {
        return $this->status === self::STATUS_PUBLISHED && $this->published_at?->isFuture();
    }

    /**
     * What a list card on the website needs.
     */
    public function toCard(): array
    {
        [$width, $height] = $this->featuredImageSize();

        return [
            'id' => $this->id,
            'title' => $this->title,
            'slug' => $this->slug,
            'excerpt' => $this->excerpt,
            'featured_image_url' => $this->featuredImageUrl(),
            'featured_image_width' => $width,
            'featured_image_height' => $height,
            'author_name' => $this->author_name,
            'published_at' => $this->published_at?->toIso8601String(),
            'category' => $this->category,
            'tags' => $this->tags ?? [],
            'is_featured' => $this->is_featured,
            'reading_minutes' => $this->readingMinutes(),
        ];
    }
}

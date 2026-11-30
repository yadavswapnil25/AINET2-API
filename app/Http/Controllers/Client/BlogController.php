<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Models\Blog;
use App\Services\Adda\HtmlSanitizer;
use App\Services\Adda\WordPressImporter;
use App\Traits\Response;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * AINET Adda: the posts admins manage in the portal and the website lists.
 */
class BlogController extends Controller
{
    use Response;

    private const SORTABLE = ['title', 'published_at', 'created_at', 'updated_at', 'views_count', 'sort_order', 'status'];

    public function __construct(private HtmlSanitizer $sanitizer)
    {
    }

    /* ------------------------------------------------------------------ */
    /* Admin                                                              */
    /* ------------------------------------------------------------------ */

    public function index(Request $request)
    {
        $query = Blog::query();

        if ($search = trim((string) $request->get('search'))) {
            $query->search($search);
        }
        if (in_array($request->get('status'), Blog::STATUSES, true)) {
            $query->where('status', $request->get('status'));
        }
        if ($request->filled('is_featured')) {
            $query->where('is_featured', $request->boolean('is_featured'));
        }

        $sortBy = in_array($request->get('sort_by'), self::SORTABLE, true) ? $request->get('sort_by') : 'published_at';
        $sortOrder = strtolower((string) $request->get('sort_order')) === 'asc' ? 'asc' : 'desc';
        $perPage = min(max((int) $request->get('per_page', 10), 1), 100);

        $blogs = $query->orderBy($sortBy, $sortOrder)->orderByDesc('id')->paginate($perPage);

        return $this->success('Posts retrieved successfully', 200, [
            'blogs' => collect($blogs->items())->map(fn (Blog $blog) => $this->adminSummary($blog)),
            'pagination' => $this->pagination($blogs),
            'counts' => [
                'all' => Blog::count(),
                'published' => Blog::where('status', Blog::STATUS_PUBLISHED)->count(),
                'draft' => Blog::where('status', Blog::STATUS_DRAFT)->count(),
            ],
        ]);
    }

    public function show($id)
    {
        $blog = Blog::find($id);
        if (! $blog) {
            return $this->notFound();
        }

        return $this->success('Post retrieved successfully', 200, ['blog' => $this->adminDetail($blog)]);
    }

    public function store(Request $request)
    {
        $validator = $this->validator($request, false);
        if ($validator->fails()) {
            return $this->error('Validation failed', 422, $validator->errors()->toArray());
        }

        try {
            $data = $this->fillFromRequest(new Blog(), $request);
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 500, ['featured_image' => [$e->getMessage()]]);
        }
        $blog = Blog::create($data);

        return $this->success('Post created successfully', 201, ['blog' => $this->adminDetail($blog)]);
    }

    public function update(Request $request, $id)
    {
        $blog = Blog::find($id);
        if (! $blog) {
            return $this->notFound();
        }

        $validator = $this->validator($request, true, $blog);
        if ($validator->fails()) {
            return $this->error('Validation failed', 422, $validator->errors()->toArray());
        }

        $oldImage = $blog->featured_image;
        try {
            $data = $this->fillFromRequest($blog, $request);
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 500, ['featured_image' => [$e->getMessage()]]);
        }
        $blog->update($data);

        if ($oldImage && $oldImage !== $blog->featured_image) {
            $this->deleteImageIfUnused($oldImage);
        }

        return $this->success('Post updated successfully', 200, ['blog' => $this->adminDetail($blog->fresh())]);
    }

    public function destroy($id)
    {
        $blog = Blog::find($id);
        if (! $blog) {
            return $this->notFound();
        }

        $blog->delete();
        if ($blog->featured_image) {
            $this->deleteImageIfUnused($blog->featured_image);
        }

        return $this->success('Post deleted successfully', 200, []);
    }

    public function bulkDestroy(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:blogs,id',
        ]);
        if ($validator->fails()) {
            return $this->error('Validation failed', 422, $validator->errors()->toArray());
        }

        $blogs = Blog::whereIn('id', $request->ids)->get();
        Blog::whereIn('id', $blogs->pluck('id'))->delete();
        $blogs->pluck('featured_image')->filter()->unique()->each(fn ($path) => $this->deleteImageIfUnused($path));

        return $this->success('Posts deleted successfully', 200, ['deleted_count' => $blogs->count()]);
    }

    /**
     * Image dropped into the article text from the editor.
     */
    public function uploadImage(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'image' => 'required|image|mimes:jpg,jpeg,png,webp,gif|max:5120',
        ], $this->pictureMessages('image'));
        if ($validator->fails()) {
            return $this->error('Validation failed', 422, $validator->errors()->toArray());
        }

        try {
            $path = $this->storePicture($request->file('image'), 'blogs/content');
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), 500, ['image' => [$e->getMessage()]]);
        }

        return $this->success('Image uploaded', 201, ['url' => url('storage/' . $path)]);
    }

    /**
     * Copy articles from a WordPress blog or category (see WordPressImporter).
     */
    public function import(Request $request, WordPressImporter $importer)
    {
        $validator = Validator::make($request->all(), [
            'url' => 'required|string|max:500',
            'status' => 'nullable|in:' . implode(',', Blog::STATUSES),
            'limit' => 'nullable|integer|min:1|max:500',
        ]);
        if ($validator->fails()) {
            return $this->error('Validation failed', 422, $validator->errors()->toArray());
        }

        // Each article is a page fetch plus its images, so a full blog takes a while.
        set_time_limit(900);

        try {
            $report = $importer->import(
                $request->input('url'),
                $request->input('status', Blog::STATUS_PUBLISHED),
                $request->filled('limit') ? (int) $request->input('limit') : null
            );
        } catch (InvalidArgumentException|RuntimeException $e) {
            return $this->error($e->getMessage(), 422, ['url' => [$e->getMessage()]]);
        }

        $count = count($report['imported']);

        return $this->success($count === 1 ? 'Imported 1 new article' : "Imported {$count} new articles", 200, $report);
    }

    /* ------------------------------------------------------------------ */
    /* Website (public)                                                   */
    /* ------------------------------------------------------------------ */

    /**
     * Published posts, newest first. Without filters, page 1 also returns the
     * post to show large at the top (latest featured, else latest), and the
     * list leaves that post out so it does not appear twice.
     */
    public function websiteIndex(Request $request)
    {
        $search = trim((string) $request->get('search'));
        $tag = trim((string) $request->get('tag'));
        $category = trim((string) $request->get('category'));
        $filtered = $search !== '' || $tag !== '' || $category !== '';
        $perPage = min(max((int) $request->get('per_page', 9), 1), 50);

        $featured = null;
        if (! $filtered) {
            $featured = Blog::published()->featured()->orderByDesc('published_at')->orderByDesc('id')->first()
                ?? Blog::published()->orderByDesc('published_at')->orderByDesc('id')->first();
        }

        $blogs = Blog::published()
            ->when($search !== '', fn ($q) => $q->search($search))
            ->when($tag !== '', fn ($q) => $q->whereJsonContains('tags', $tag))
            ->when($category !== '', fn ($q) => $q->where('category', $category))
            ->when($featured, fn ($q) => $q->whereKeyNot($featured->id))
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return $this->success('Posts retrieved successfully', 200, [
            'featured' => $featured && (int) $request->get('page', 1) === 1 ? $featured->toCard() : null,
            'blogs' => collect($blogs->items())->map(fn (Blog $blog) => $blog->toCard()),
            'pagination' => $this->pagination($blogs),
            'tags' => $this->popularTags(),
        ]);
    }

    public function websiteShow(string $slug)
    {
        $blog = Blog::published()->where('slug', $slug)->first();
        if (! $blog) {
            return $this->error('Post not found', 404, ['message' => 'No published post found at this address']);
        }

        // Straight to the table so a page view does not change updated_at.
        DB::table('blogs')->where('id', $blog->id)->increment('views_count');

        $content = $blog->contentForDisplay();
        $imageUrl = $blog->featuredImageUrl();
        $date = $blog->published_at ?? $blog->created_at;

        $older = Blog::published()->where(fn ($q) => $q->where('published_at', '<', $date)
            ->orWhere(fn ($q) => $q->where('published_at', $date)->where('id', '<', $blog->id)))
            ->orderByDesc('published_at')->orderByDesc('id')->first(['id', 'title', 'slug']);
        $newer = Blog::published()->where(fn ($q) => $q->where('published_at', '>', $date)
            ->orWhere(fn ($q) => $q->where('published_at', $date)->where('id', '>', $blog->id)))
            ->orderBy('published_at')->orderBy('id')->first(['id', 'title', 'slug']);

        $related = collect();
        foreach (array_slice($blog->tags ?? [], 0, 5) as $tag) {
            $related = $related->merge(Blog::published()->whereKeyNot($blog->id)->whereJsonContains('tags', $tag)
                ->orderByDesc('published_at')->limit(3)->get());
        }
        $related = $related->unique('id')->take(3);
        if ($related->count() < 3) {
            $related = $related->merge(Blog::published()->whereKeyNot($blog->id)->whereNotIn('id', $related->pluck('id'))
                ->orderByDesc('published_at')->limit(3 - $related->count())->get());
        }

        return $this->success('Post retrieved successfully', 200, [
            'blog' => $blog->toCard() + [
                'content' => $content,
                // Skip the big picture above the text when the text already starts with it.
                'show_featured_image' => $imageUrl !== null && ! str_contains($content, $imageUrl),
                'meta_title' => $blog->meta_title ?: $blog->title,
                'meta_description' => $blog->meta_description ?: $blog->excerpt,
                'views_count' => $blog->views_count + 1,
            ],
            'previous' => $older?->only(['title', 'slug']),
            'next' => $newer?->only(['title', 'slug']),
            'related' => $related->values()->map(fn (Blog $b) => $b->toCard()),
        ]);
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                            */
    /* ------------------------------------------------------------------ */

    private function validator(Request $request, bool $updating, ?Blog $blog = null)
    {
        $validator = Validator::make($request->all(), [
            'title' => ($updating ? 'sometimes|' : '') . 'required|string|max:255',
            'slug' => 'nullable|string|max:200',
            'content' => 'nullable|string',
            'excerpt' => 'nullable|string|max:1000',
            'author_name' => 'nullable|string|max:255',
            'status' => ($updating ? 'sometimes|' : '') . 'required|in:' . implode(',', Blog::STATUSES),
            'published_at' => 'nullable|date',
            'tags' => 'nullable',
            'category' => 'nullable|string|max:100',
            'meta_title' => 'nullable|string|max:255',
            'meta_description' => 'nullable|string|max:500',
            'is_featured' => 'nullable|boolean',
            'sort_order' => 'nullable|integer|min:0',
            'featured_image' => 'nullable|image|mimes:jpg,jpeg,png,webp,gif|max:5120',
            'remove_featured_image' => 'nullable|boolean',
        ], $this->pictureMessages('featured_image'));

        $validator->after(function ($validator) use ($request, $blog) {
            $status = $request->input('status', $blog?->status);
            $content = $request->has('content') ? $request->input('content') : $blog?->content;
            if ($status === Blog::STATUS_PUBLISHED && HtmlSanitizer::plainText($content) === '' && ! str_contains((string) $content, '<img')) {
                $validator->errors()->add('content', 'Add the article text before publishing.');
            }
        });

        return $validator;
    }

    /**
     * Turn the request into model attributes (only fields that were sent are changed).
     */
    private function fillFromRequest(Blog $blog, Request $request): array
    {
        $data = [];

        foreach (['title', 'author_name', 'category', 'meta_title', 'meta_description', 'status'] as $field) {
            if ($request->has($field)) {
                $value = $request->input($field);
                $data[$field] = is_string($value) ? trim($value) : $value;
            }
        }

        if ($request->has('content')) {
            $data['content'] = Blog::relativiseStorageUrls($this->sanitizer->sanitize($request->input('content')));
        }

        if ($request->has('excerpt') || ! $blog->exists) {
            $excerpt = trim((string) $request->input('excerpt'));
            $data['excerpt'] = $excerpt !== '' ? $excerpt : Blog::excerptFrom($data['title'] ?? $blog->title, $data['content'] ?? $blog->content);
        }

        if ($request->has('tags')) {
            $tags = $request->input('tags');
            $tags = is_array($tags) ? $tags : explode(',', (string) $tags);
            $tags = array_values(array_unique(array_filter(array_map(fn ($t) => Str::limit(trim((string) $t), 50, ''), $tags), 'strlen')));
            $data['tags'] = $tags ? array_slice($tags, 0, 15) : null;
        }

        if ($request->has('is_featured')) {
            $data['is_featured'] = $request->boolean('is_featured');
        }
        if ($request->has('sort_order')) {
            $data['sort_order'] = (int) $request->input('sort_order');
        }

        if ($request->has('published_at')) {
            // The portal sends ISO 8601 with an offset; store it in the app's timezone.
            $data['published_at'] = $request->input('published_at')
                ? Carbon::parse($request->input('published_at'))->setTimezone(config('app.timezone'))
                : null;
        }
        $status = $data['status'] ?? $blog->status;
        $publishedAt = array_key_exists('published_at', $data) ? $data['published_at'] : $blog->published_at;
        if ($status === Blog::STATUS_PUBLISHED && ! $publishedAt) {
            $data['published_at'] = now();
        }

        $title = $data['title'] ?? $blog->title;
        $wantedSlug = trim((string) $request->input('slug'));
        if ($wantedSlug !== '' && Str::slug($wantedSlug) !== $blog->slug) {
            $data['slug'] = Blog::uniqueSlug($wantedSlug, $blog->id);
        } elseif (! $blog->exists) {
            $data['slug'] = Blog::uniqueSlug($title);
        }

        if ($request->hasFile('featured_image')) {
            $data['featured_image'] = $this->storePicture($request->file('featured_image'), 'blogs/featured');
        } elseif ($request->boolean('remove_featured_image')) {
            $data['featured_image'] = null;
        }

        return $data;
    }

    /**
     * Save an uploaded picture on the public disk. The disk is set not to throw,
     * so without this check a folder the web server cannot write to (e.g. one
     * created by running artisan as root) would fail silently.
     */
    private function storePicture(UploadedFile $file, string $folder): string
    {
        try {
            $path = $file->store($folder, 'public');
        } catch (Throwable $e) {
            // e.g. "Unable to create a directory" when the folder belongs to root
            report($e);
            $path = false;
        }

        if (! $path) {
            throw new RuntimeException("The picture could not be saved on the server: the web server cannot write to storage/app/public/{$folder}. Check that folder's owner and permissions.");
        }

        return $path;
    }

    /**
     * Messages for picture fields that say what is wrong, including this
     * server's upload limit (PHP refuses bigger files before Laravel sees them).
     */
    private function pictureMessages(string $field): array
    {
        $limit = $this->serverUploadLimit();

        return [
            "{$field}.uploaded" => "The picture could not be uploaded: this server accepts files up to {$limit}. Choose a smaller picture.",
            "{$field}.image" => 'The file must be a picture (JPG, PNG, WebP or GIF).',
            "{$field}.mimes" => 'The picture must be a JPG, PNG, WebP or GIF file.',
            "{$field}.max" => 'The picture must be 5 MB or smaller.',
        ];
    }

    /**
     * The smaller of PHP's upload_max_filesize and post_max_size, e.g. "2 MB".
     */
    private function serverUploadLimit(): string
    {
        $limits = array_filter([
            $this->iniBytes(ini_get('upload_max_filesize')),
            $this->iniBytes(ini_get('post_max_size')),
        ]);
        $bytes = $limits ? min($limits) : 0;
        if ($bytes === 0) {
            return 'the size set in php.ini';
        }

        return $bytes >= 1048576 ? round($bytes / 1048576, 1) . ' MB' : round($bytes / 1024) . ' KB';
    }

    /**
     * php.ini shorthand ("2M", "512K", "1G") in bytes; 0 for unset or unlimited.
     */
    private function iniBytes(string|false $value): int
    {
        $value = trim((string) $value);
        if ($value === '' || ! is_numeric(rtrim($value, 'kKmMgG'))) {
            return 0;
        }
        $number = (float) $value;

        return (int) match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }

    /**
     * Delete a stored image once no post uses it as its picture or in its text.
     */
    private function deleteImageIfUnused(string $path): void
    {
        if (! str_starts_with($path, 'blogs/')) {
            return;
        }

        $inUse = Blog::where('featured_image', $path)->exists()
            || Blog::where('content', 'LIKE', '%/storage/' . $path . '%')->exists();

        if (! $inUse) {
            Storage::disk('public')->delete($path);
        }
    }

    private function adminSummary(Blog $blog): array
    {
        return [
            'id' => $blog->id,
            'title' => $blog->title,
            'slug' => $blog->slug,
            'excerpt' => $blog->excerpt,
            'featured_image_url' => $blog->featuredImageUrl(),
            'author_name' => $blog->author_name,
            'status' => $blog->status,
            'is_scheduled' => $blog->isScheduled(),
            'published_at' => $blog->published_at?->toIso8601String(),
            'is_featured' => $blog->is_featured,
            'sort_order' => $blog->sort_order,
            'views_count' => $blog->views_count,
            'category' => $blog->category,
            'tags' => $blog->tags ?? [],
            'is_imported' => $blog->source_url !== null,
            'updated_at' => $blog->updated_at?->toIso8601String(),
        ];
    }

    private function adminDetail(Blog $blog): array
    {
        return $this->adminSummary($blog) + [
            'content' => $blog->contentForDisplay(),
            'meta_title' => $blog->meta_title,
            'meta_description' => $blog->meta_description,
            'source_url' => $blog->source_url,
        ];
    }

    /**
     * Tags worth offering as filters: used by at least two published posts, most used first.
     */
    private function popularTags(): array
    {
        $counts = [];
        foreach (Blog::published()->whereNotNull('tags')->pluck('tags') as $tags) {
            foreach ((array) $tags as $tag) {
                $counts[$tag] = ($counts[$tag] ?? 0) + 1;
            }
        }

        return collect($counts)
            ->filter(fn ($count) => $count >= 2)
            ->map(fn ($count, $name) => ['name' => (string) $name, 'count' => $count])
            ->sortBy([['count', 'desc'], ['name', 'asc']])
            ->take(12)
            ->values()
            ->all();
    }

    private function pagination($paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
        ];
    }

    private function notFound()
    {
        return $this->error('Post not found', 404, ['message' => 'No post found with the given ID']);
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * AINET Adda posts live in `blogs`.
 *
 * The table came over from the old site with only title (50 chars), image and
 * desc. This brings it up to what the Blog model, the admin screen and the
 * website need, and keeps the old posts as published articles. On a database
 * without the old table it simply creates it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('blogs')) {
            Schema::create('blogs', function (Blueprint $table) {
                $table->id();
                $table->string('title');
                $table->string('slug')->unique();
                $table->text('excerpt')->nullable();
                $table->longText('content')->nullable();
                $table->string('featured_image')->nullable();
                $table->string('author_name')->nullable();
                $table->unsignedBigInteger('author_id')->nullable();
                $table->string('status', 20)->default('draft');
                $table->timestamp('published_at')->nullable();
                $table->json('tags')->nullable();
                $table->string('category', 100)->nullable();
                $table->string('meta_title')->nullable();
                $table->string('meta_description', 500)->nullable();
                $table->boolean('is_featured')->default(false);
                $table->integer('sort_order')->default(0);
                $table->unsignedInteger('views_count')->default(0);
                $table->string('source_url', 500)->nullable()->unique();
                $table->timestamps();
                $table->index(['status', 'published_at']);
            });

            return;
        }

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            // The old table is utf8mb3, which cannot hold characters such as emoji.
            DB::statement('ALTER TABLE blogs CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        }

        $addedSlug = ! Schema::hasColumn('blogs', 'slug');
        $addedSource = ! Schema::hasColumn('blogs', 'source_url');

        $columns = [
            'slug' => fn (Blueprint $t) => $t->string('slug')->nullable()->after('title'),
            'excerpt' => fn (Blueprint $t) => $t->text('excerpt')->nullable()->after('slug'),
            'content' => fn (Blueprint $t) => $t->longText('content')->nullable()->after('excerpt'),
            'featured_image' => fn (Blueprint $t) => $t->string('featured_image')->nullable()->after('content'),
            'author_name' => fn (Blueprint $t) => $t->string('author_name')->nullable()->after('featured_image'),
            'author_id' => fn (Blueprint $t) => $t->unsignedBigInteger('author_id')->nullable()->after('author_name'),
            'status' => fn (Blueprint $t) => $t->string('status', 20)->default('draft')->after('author_id'),
            'published_at' => fn (Blueprint $t) => $t->timestamp('published_at')->nullable()->after('status'),
            'tags' => fn (Blueprint $t) => $t->json('tags')->nullable()->after('published_at'),
            'category' => fn (Blueprint $t) => $t->string('category', 100)->nullable()->after('tags'),
            'meta_title' => fn (Blueprint $t) => $t->string('meta_title')->nullable()->after('category'),
            'meta_description' => fn (Blueprint $t) => $t->string('meta_description', 500)->nullable()->after('meta_title'),
            'is_featured' => fn (Blueprint $t) => $t->boolean('is_featured')->default(false)->after('meta_description'),
            'sort_order' => fn (Blueprint $t) => $t->integer('sort_order')->default(0)->after('is_featured'),
            'views_count' => fn (Blueprint $t) => $t->unsignedInteger('views_count')->default(0)->after('sort_order'),
            'source_url' => fn (Blueprint $t) => $t->string('source_url', 500)->nullable()->after('views_count'),
        ];

        foreach ($columns as $column => $define) {
            if (! Schema::hasColumn('blogs', $column)) {
                Schema::table('blogs', fn (Blueprint $table) => $define($table));
            }
        }

        $this->copyLegacyPosts();

        Schema::table('blogs', function (Blueprint $table) use ($addedSlug, $addedSource) {
            $table->string('title')->nullable(false)->change();
            $table->string('slug')->nullable(false)->change();

            if ($addedSlug) {
                $table->unique('slug');
                $table->index(['status', 'published_at']);
            }
            if ($addedSource) {
                $table->unique('source_url');
            }
        });

        foreach (['desc', 'image'] as $legacy) {
            if (Schema::hasColumn('blogs', $legacy)) {
                Schema::table('blogs', fn (Blueprint $table) => $table->dropColumn($legacy));
            }
        }
    }

    /**
     * Old posts: move desc/image into content/featured_image and publish them
     * on their original date.
     */
    private function copyLegacyPosts(): void
    {
        $hasDesc = Schema::hasColumn('blogs', 'desc');
        $hasImage = Schema::hasColumn('blogs', 'image');
        $taken = DB::table('blogs')->whereNotNull('slug')->pluck('slug')->all();

        foreach (DB::table('blogs')->orderBy('id')->get() as $row) {
            $isLegacy = $row->slug === null;
            $title = trim((string) $row->title) !== '' ? trim($row->title) : 'Untitled';
            $content = $row->content ?? ($hasDesc ? $row->desc : null);
            $image = $row->featured_image ?? (($hasImage && $row->image) ? str_replace('\\', '/', $row->image) : null);

            $update = [
                'title' => $title,
                'content' => $content,
                'featured_image' => $image,
            ];

            if ($isLegacy) {
                $base = Str::slug($title) ?: 'post';
                $slug = $base;
                for ($i = 2; in_array($slug, $taken, true); $i++) {
                    $slug = "{$base}-{$i}";
                }
                $taken[] = $slug;

                $text = trim(preg_replace('/\s+/u', ' ', str_replace("\xC2\xA0", ' ', html_entity_decode(strip_tags((string) $content), ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
                // Most old posts start by repeating their title; leave it out of the summary.
                if (mb_stripos($text, $title) === 0) {
                    $text = preg_replace('/^[\s:\-–—]+/u', '', mb_substr($text, mb_strlen($title)));
                }

                $update += [
                    'slug' => $slug,
                    'excerpt' => $row->excerpt ?? ($text !== '' ? Str::limit($text, 240) : null),
                    'status' => 'published',
                    'published_at' => $row->published_at ?? $row->created_at,
                ];
            }

            DB::table('blogs')->where('id', $row->id)->update($update);
        }
    }

    /**
     * Back to the old title/image/desc shape. Titles are not cut back to 50
     * characters, so nothing written since is lost.
     */
    public function down(): void
    {
        if (! Schema::hasTable('blogs')) {
            return;
        }

        Schema::table('blogs', function (Blueprint $table) {
            if (! Schema::hasColumn('blogs', 'image')) {
                $table->string('image')->nullable()->after('title');
            }
            if (! Schema::hasColumn('blogs', 'desc')) {
                $table->text('desc')->nullable()->after('image');
            }
        });

        DB::table('blogs')->update([
            'image' => DB::raw('featured_image'),
            'desc' => DB::raw('content'),
        ]);

        Schema::table('blogs', function (Blueprint $table) {
            $table->dropUnique(['slug']);
            $table->dropUnique(['source_url']);
            $table->dropIndex(['status', 'published_at']);
            $table->dropColumn([
                'slug', 'excerpt', 'content', 'featured_image', 'author_name', 'author_id', 'status',
                'published_at', 'tags', 'category', 'meta_title', 'meta_description', 'is_featured',
                'sort_order', 'views_count', 'source_url',
            ]);
            $table->string('title')->nullable()->change();
        });
    }
};

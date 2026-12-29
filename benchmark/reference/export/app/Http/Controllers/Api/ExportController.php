<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Post;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ExportController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'tag' => ['nullable', 'string'],
            'all' => ['nullable', 'string'],
        ]);

        $user = $request->user();
        $all = ($validated['all'] ?? null) === '1';

        if ($all && ! $user->isAdmin()) {
            return response()->json(['message' => 'Only an admin can export the posts of all users.'], 403);
        }

        $query = Post::query()
            ->with('author')
            ->withCount('comments')
            ->with(['tags' => fn ($builder) => $builder->orderBy('name')])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if (! $all) {
            $query->where('posts.user_id', $user->id);
        }

        $tag = $validated['tag'] ?? null;

        if ($tag !== null && $tag !== '') {
            $normalizedTag = strtolower(trim($tag));

            $query->whereHas('tags', function ($builder) use ($normalizedTag): void {
                $builder->whereRaw('LOWER(tags.name) = ?', [$normalizedTag]);
            });
        }

        $q = $validated['q'] ?? null;

        if ($q !== null && $q !== '') {
            $escaped = addcslashes(strtolower($q), '%_\\');
            $term = '%'.$escaped.'%';

            $query->where(function ($builder) use ($term): void {
                $builder->whereRaw('LOWER(posts.title) LIKE ? ESCAPE ?', [$term, '\\'])
                    ->orWhereRaw('LOWER(posts.body) LIKE ? ESCAPE ?', [$term, '\\']);
            });
        }

        $posts = $query->get();

        $csv = $this->toCsv($posts);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="posts.csv"',
        ]);
    }

    /**
     * @param  iterable<Post>  $posts
     */
    private function toCsv(iterable $posts): string
    {
        $output = fopen('php://temp', 'r+b');

        if ($output === false) {
            return '';
        }

        fputcsv($output, ['id', 'title', 'author', 'created_at', 'comments_count', 'tags'], ',', '"', '');

        foreach ($posts as $post) {
            $tags = $post->tags->pluck('name')->all();
            sort($tags);

            fputcsv($output, [
                $post->id,
                $this->guardFormula((string) $post->title),
                $this->guardFormula((string) $post->author->name),
                $post->created_at?->toJSON() ?? '',
                (int) $post->comments_count,
                $this->guardFormula(implode(';', $tags)),
            ], ',', '"', '');
        }

        rewind($output);
        $csv = stream_get_contents($output);
        fclose($output);

        return $csv === false ? '' : $csv;
    }

    private function guardFormula(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@'], true)) {
            return "'".$value;
        }

        return $value;
    }
}

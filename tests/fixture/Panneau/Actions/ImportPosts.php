<?php

namespace TestApp\Panneau\Actions;

use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Panneau\Actions\Action;
use Panneau\Actions\ActionRefresh;
use Panneau\Actions\ActionResult;
use Panneau\Actions\ActionReview;
use Panneau\Actions\ActionScope;
use Panneau\Actions\ActionValues;
use Panneau\Fields\File;
use TestApp\Models\Post;

/**
 * Imports posts from a file with one title per line, reviewed before it runs (panneau-js decision
 * 0145): a blank title fails and stops the import, a title already there is skipped.
 */
class ImportPosts extends Action
{
    public function scope(): array
    {
        return [ActionScope::Resource];
    }

    public function supportsReview(): bool
    {
        return true;
    }

    public function fields(): array
    {
        return [File::make('file')->accept(['text/plain', 'text/csv'])->required()];
    }

    public function review(Collection $items, ActionValues $values, ActionReview $review): ActionReview
    {
        $review->columns(['line' => 'Line', 'title' => 'Title']);
        $lines = $this->lines($values);
        foreach ($lines as $line => $title) {
            $row = ['line' => $line, 'title' => $title];
            if ($title === '') {
                $review->failed($row, 'The title is required.');
            } elseif (Post::query()->where('title', $title)->exists()) {
                $review->skipped($row, 'Already there.');
            } else {
                $review->row($row);
            }
        }
        if (in_array('', $lines, true)) {
            $review->blocked()->message('A line without a title stops the import.');
        } else {
            $review->message(count($lines).' lines read.');
        }

        return $review;
    }

    public function handle(Collection $items, ActionValues $values, ActionResult $result): ActionResult
    {
        $lines = $this->lines($values);
        if (in_array('', $lines, true)) {
            throw ValidationException::withMessages(['file' => 'A line without a title stops the import.']);
        }
        $created = 0;
        foreach ($lines as $title) {
            if (! Post::query()->where('title', $title)->exists()) {
                Post::query()->create(['title' => $title, 'team_id' => 1]);
                $created++;
            }
        }

        return $result->message($created.' posts imported.')->refresh(ActionRefresh::List);
    }

    /**
     * The titles of the file, by line number.
     *
     * @return array<int, string>
     */
    private function lines(ActionValues $values): array
    {
        $file = $values->file('file');
        if ($file === null) {
            throw ValidationException::withMessages(['file' => 'The file can not be read.']);
        }
        $lines = preg_split('/\R/', rtrim($file->contents())) ?: [];
        $titles = [];
        foreach ($lines as $index => $line) {
            $titles[$index + 1] = trim($line);
        }

        return $titles;
    }
}

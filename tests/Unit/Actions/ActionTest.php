<?php

namespace Panneau\Tests\Unit\Actions;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use LogicException;
use Panneau\Actions\Action;
use Panneau\Actions\ActionPlacement;
use Panneau\Actions\ActionRefresh;
use Panneau\Actions\ActionResult;
use Panneau\Actions\ActionReview;
use Panneau\Actions\ActionScope;
use Panneau\Actions\ActionValues;
use Panneau\Actions\ClientAction;
use Panneau\Actions\DeleteAction;
use Panneau\Actions\EditAction;
use Panneau\Actions\LinkAction;
use Panneau\Actions\RestoreAction;
use Panneau\Actions\ShowAction;
use Panneau\Uploads\Upload;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use TestApp\Models\PostStatus;
use TestApp\Panneau\Actions\ImportPosts;
use TestApp\Panneau\Actions\PublishPosts;

class ActionTest extends TestCase
{
    public function test_ids_and_labels_come_from_the_class_name(): void
    {
        $this->assertSame('publish-posts', (new PublishPosts)->id());
        $this->assertSame('Publish posts', (new PublishPosts)->label());
        $this->assertSame('send-newsletter', (new SendNewsletterAction)->id());
    }

    public function test_defaults(): void
    {
        $definition = (new SendNewsletterAction)->toDefinition();

        $this->assertSame([
            'id' => 'send-newsletter',
            'label' => 'Send newsletter',
            'kind' => 'server',
            'scope' => ['item', 'selection'],
        ], $definition);
    }

    public function test_link_and_client_actions_need_a_target(): void
    {
        $this->expectException(LogicException::class);

        LinkAction::make('preview')->toDefinition();
    }

    public function test_client_actions_need_a_component(): void
    {
        $this->expectException(LogicException::class);

        ClientAction::make('copy')->toDefinition();
    }

    public function test_client_actions_say_whether_they_run_on_items(): void
    {
        // Those that do get an ability on each item (#214)
        $this->assertTrue(ClientAction::make('copy')->appliesToItems());
        $this->assertTrue(ClientAction::make('copy')->scope([ActionScope::Selection])->appliesToItems());
        $this->assertFalse(ClientAction::make('import')->scope([ActionScope::Resource])->appliesToItems());
    }

    public function test_link_actions_can_use_a_route(): void
    {
        $this->assertSame(
            ['id' => 'site', 'label' => 'Site', 'kind' => 'link', 'scope' => ['resource'], 'destructive' => true, 'confirm' => true, 'route' => 'site'],
            LinkAction::make('site')->route('site')->scope([ActionScope::Resource])->destructive()->confirm()->toDefinition(),
        );
    }

    public function test_link_actions_can_open_in_a_new_tab(): void
    {
        $this->assertSame(
            ['id' => 'site', 'label' => 'View on site', 'kind' => 'link', 'scope' => ['item'], 'url' => '/posts/{id}', 'newTab' => true],
            LinkAction::make('site')->label('View on site')->url('/posts/{id}')->scope([ActionScope::Item])->newTab()->toDefinition(),
        );
        $this->assertArrayNotHasKey('newTab', LinkAction::make('site')->url('/posts/{id}')->toDefinition());
        $this->assertArrayNotHasKey('newTab', LinkAction::make('site')->url('/posts/{id}')->newTab(false)->toDefinition());
    }

    public function test_the_built_in_links_need_no_target_nor_label(): void
    {
        // The app resolves them to its routes, and labels them in the user's locale
        $this->assertSame(['id' => 'edit', 'kind' => 'link', 'scope' => ['item']], EditAction::make()->toDefinition());
        $this->assertSame(['id' => 'show', 'kind' => 'link', 'scope' => ['item']], (new ShowAction)->toDefinition());
    }

    public function test_the_built_in_links_send_what_the_project_sets(): void
    {
        $this->assertSame(
            ['id' => 'edit', 'label' => 'Open', 'icon' => 'pencil', 'kind' => 'link', 'scope' => ['item'], 'placement' => ['row', 'menu'], 'route' => 'orders.edit'],
            EditAction::make()->label('Open')->icon('pencil')->placement([ActionPlacement::Row, ActionPlacement::Menu])->route('orders.edit')->toDefinition(),
        );
        $this->assertSame(
            ['id' => 'show', 'kind' => 'link', 'scope' => ['item'], 'url' => '/orders/{id}'],
            ShowAction::make()->url('/orders/{id}')->toDefinition(),
        );
    }

    public function test_a_link_action_without_a_target_named_edit_points_to_edit_action(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(EditAction::class);

        LinkAction::make('edit')->toDefinition();
    }

    public function test_actions_can_have_a_tone(): void
    {
        $site = LinkAction::make('site')->url('https://example.com/{id}')->tone('info')->toDefinition();
        $this->assertSame('info', $site['tone']);
        $this->assertArrayNotHasKey('tone', LinkAction::make('jobs')->url('/jobs')->toDefinition());

        $publish = new class extends Action
        {
            public function tone(): ?string
            {
                return 'success';
            }

            public function handle(Collection $items, ActionValues $values, ActionResult $result): ActionResult
            {
                return $result;
            }
        };
        $this->assertSame('success', $publish->toDefinition()['tone']);
        $this->assertArrayNotHasKey('tone', (new PublishPosts)->toDefinition());
    }

    public function test_a_tone_is_a_tone_name(): void
    {
        $this->expectException(InvalidArgumentException::class);

        LinkAction::make('site')->url('/site')->tone('Brand Blue');
    }

    public function test_results(): void
    {
        $result = new ActionResult(fn (object $item): string => (string) $item->id);
        $result
            ->failed((object) ['id' => 2], 'Broken')
            ->skipped('3', 'forbidden')
            ->succeeded((object) ['id' => 4])
            ->failed('4')
            ->succeeded('5')
            ->message('Done')
            ->refresh(ActionRefresh::List)
            ->redirect('/posts')
            ->download('https://example.com/export.csv', 'export.csv', new \DateTimeImmutable('2026-10-15T18:00:00Z'));

        $this->assertTrue($result->reported('2'));
        $this->assertFalse($result->reported('1'));
        $this->assertSame([
            'message' => 'Done',
            'summary' => ['succeeded' => 2, 'failed' => 2, 'skipped' => 1],
            'results' => [
                ['id' => '2', 'status' => 'failed', 'message' => 'Broken'],
                ['id' => '3', 'status' => 'skipped', 'reason' => 'forbidden'],
                ['id' => '4', 'status' => 'failed'],
            ],
            'refresh' => 'list',
            'redirect' => '/posts',
            'download' => ['url' => 'https://example.com/export.csv', 'filename' => 'export.csv', 'expiresAt' => '2026-10-15T18:00:00+00:00'],
        ], $result->toArray(['1', '2', '3']));
    }

    public function test_the_built_in_actions_are_not_extension_points(): void
    {
        // The links are replaced with make(), and restore is only the undo of delete
        foreach ([EditAction::class, ShowAction::class, RestoreAction::class] as $class) {
            $this->assertTrue((new ReflectionClass($class))->isFinal(), $class.' is final');
        }
        // A subclass of delete changes how it looks, never what it does
        $delete = new ReflectionClass(DeleteAction::class);
        $this->assertFalse($delete->isFinal());
        foreach (['id', 'destructive', 'supportsDryRun', 'inverse', 'handle'] as $method) {
            $this->assertTrue($delete->getMethod($method)->isFinal(), 'DeleteAction::'.$method.'() is final');
        }
        foreach (['label', 'icon', 'confirm'] as $method) {
            $this->assertFalse($delete->getMethod($method)->isFinal(), 'DeleteAction::'.$method.'() can be overridden');
        }
    }

    public function test_redirect_to_a_route(): void
    {
        $result = (new ActionResult(fn (object $item): string => ''))->redirect('', 'posts.show', ['id' => '1']);

        $this->assertSame(['route' => 'posts.show', 'params' => ['id' => '1']], $result->toArray()['redirect']);
    }

    public function test_values(): void
    {
        $values = new ActionValues(['notify' => '1', 'note' => 'Hi', 'nested' => ['a' => 1]]);

        $this->assertTrue($values->boolean('notify'));
        $this->assertFalse($values->boolean('missing'));
        $this->assertSame('Hi', $values->string('note'));
        $this->assertSame(1, $values->get('nested.a'));
        $this->assertTrue($values->has('nested.a'));
    }

    public function test_uploads_in_values(): void
    {
        $upload = new Upload;
        $values = new ActionValues(
            ['file' => ['upload' => 'upl_1'], 'note' => 'Hi'],
            fn (mixed $value): ?Upload => $value === ['upload' => 'upl_1'] ? $upload : null,
        );

        $this->assertSame($upload, $values->upload('file'));
        $this->assertNull($values->upload('note'));
        $this->assertNull((new ActionValues(['file' => ['upload' => 'upl_1']]))->upload('file'));
    }

    public function test_the_file_of_a_parameter_sent_in_the_request(): void
    {
        $values = new ActionValues([
            'file' => UploadedFile::fake()->createWithContent('posts.csv', "title\nHome\n"),
            'note' => 'Hi',
        ]);

        $file = $values->file('file');
        $this->assertNotNull($file);
        $this->assertSame(['posts.csv', 11], [$file->name, $file->size]);
        $this->assertSame("title\nHome\n", $file->contents());
        $stream = $file->readStream();
        $this->assertSame('title', fgets($stream, 6));
        fclose($stream);
        $this->assertNull($values->file('note'));
        $this->assertNull($values->file('missing'));
        $failed = new UploadedFile(__FILE__, 'partial.csv', 'text/csv', UPLOAD_ERR_PARTIAL, true);
        $this->assertNull((new ActionValues(['file' => $failed]))->file('file'));
    }

    public function test_an_action_that_answers_reviews_says_so(): void
    {
        $this->assertTrue((new ImportPosts)->toDefinition()['review']);
        $this->assertArrayNotHasKey('review', (new PublishPosts)->toDefinition());
    }

    public function test_an_action_that_answers_reviews_needs_a_review(): void
    {
        $this->expectException(LogicException::class);

        (new ReviewedWithoutReview)->review(collect(), new ActionValues, new ActionReview);
    }

    public function test_a_review_counts_its_rows_and_keeps_its_columns(): void
    {
        $review = (new ActionReview)
            ->columns(['line' => 'Line', 'title' => 'Title', 'status' => 'Status'])
            ->row(['line' => 2, 'title' => 'Home', 'status' => PostStatus::Draft, 'secret' => 'Left out'])
            ->failed(['line' => 3, 'title' => null], 'The title is required.')
            ->skipped(['line' => 4, 'title' => 'Contact'])
            ->message('3 lines read.');

        $this->assertSame([
            'message' => '3 lines read.',
            'summary' => ['succeeded' => 1, 'failed' => 1, 'skipped' => 1],
            'review' => [
                'columns' => [
                    ['id' => 'line', 'label' => 'Line'],
                    ['id' => 'title', 'label' => 'Title'],
                    ['id' => 'status', 'label' => 'Status'],
                ],
                'rows' => [
                    ['values' => ['line' => 2, 'title' => 'Home', 'status' => 'draft']],
                    ['values' => ['line' => 3, 'title' => null], 'status' => 'failed', 'message' => 'The title is required.'],
                    ['values' => ['line' => 4, 'title' => 'Contact'], 'status' => 'skipped'],
                ],
            ],
        ], $review->toArray());
    }

    public function test_a_review_sends_its_first_rows_and_counts_them_all(): void
    {
        $review = (new ActionReview)->columns(['line' => 'Line'])->blocked();
        for ($line = 1; $line <= ActionReview::ROW_LIMIT + 10; $line++) {
            $review->row(['line' => $line]);
        }
        $review->failed(['line' => 0], 'Too late.');

        $answer = $review->toArray();
        // The ready rows past the limit are left out, not the failed one
        $this->assertCount(ActionReview::ROW_LIMIT + 1, $answer['review']['rows']);
        $this->assertSame('failed', $answer['review']['rows'][ActionReview::ROW_LIMIT]['status']);
        $this->assertSame(ActionReview::ROW_LIMIT + 11, $answer['review']['total']);
        $this->assertTrue($answer['review']['blocked']);
        $this->assertSame(['succeeded' => ActionReview::ROW_LIMIT + 10, 'failed' => 1, 'skipped' => 0], $answer['summary']);
        $this->assertArrayNotHasKey('message', $answer);
    }

    public function test_a_row_without_cells_is_an_object(): void
    {
        $answer = (new ActionReview)->columns(['title' => 'Title'])->row(['other' => 'Left out'])->toArray();

        $this->assertSame('{"values":{}}', json_encode($answer['review']['rows'][0]));
    }

    public function test_a_review_sends_the_rows_to_fix_after_its_limit(): void
    {
        $review = (new ActionReview)->columns(['line' => 'Line']);
        for ($line = 1; $line <= ActionReview::ROW_LIMIT; $line++) {
            $review->row(['line' => $line]);
        }
        $review->row(['line' => 501])->failed(['line' => 502], 'Unknown.')->skipped(['line' => 503]);

        $rows = $review->toArray()['review']['rows'];
        $this->assertCount(ActionReview::ROW_LIMIT + 2, $rows);
        $this->assertSame([502, 503], array_map(fn (array $row): int => $row['values']['line'], array_slice($rows, -2)));
    }

    public function test_a_review_checks_every_value_and_needs_columns(): void
    {
        $review = (new ActionReview)->columns(['line' => 'Line']);
        for ($line = 1; $line <= ActionReview::ROW_LIMIT; $line++) {
            $review->row(['line' => $line]);
        }
        try {
            $review->row(['line' => ['not', 'a', 'cell']]);
            $this->fail('A value past the limit is checked too.');
        } catch (InvalidArgumentException) {
        }

        $this->expectException(LogicException::class);
        (new ActionReview)->row(['line' => 1])->toArray();
    }

    public function test_a_review_refuses_a_value_that_is_not_a_cell(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The value of the column "tags" must be a string, a number, a boolean or null.');

        (new ActionReview)->row(['tags' => ['a', 'b']]);
    }
}

class ReviewedWithoutReview extends Action
{
    public function supportsReview(): bool
    {
        return true;
    }

    public function handle(Collection $items, ActionValues $values, ActionResult $result): ActionResult
    {
        return $result;
    }
}

class SendNewsletterAction extends Action
{
    public function handle(Collection $items, ActionValues $values, ActionResult $result): ActionResult
    {
        return $result;
    }
}

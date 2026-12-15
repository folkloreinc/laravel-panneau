<?php

namespace Panneau\Tests\Feature\Agents;

use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Panneau\Agents\AgentCaller;
use Panneau\Agents\ToolCall;
use Panneau\Agents\ToolResult;
use Panneau\Agents\Tools\RunAction;
use Panneau\Support\Facade as Panneau;
use Panneau\Tests\Feature\Http\HttpTestCase;
use TestApp\Models\Comment;
use TestApp\Models\Document;
use TestApp\Panneau\Resources\CommentsResource;
use TestApp\Panneau\Resources\DocumentsWithCommentsResource;
use TestApp\Policies\CommentPolicy;

/**
 * `run_action` on a delete that items go with: it asks first, with the dry run that lists them,
 * and deletes the ones the user chose (panneau-js decision 0137).
 */
class RunActionRelatedTest extends HttpTestCase
{
    private AgentCaller $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = new AgentCaller('7', 'Assistant');
        Gate::policy(Comment::class, CommentPolicy::class);
        Panneau::allowWithoutPolicies();
        Panneau::resources([DocumentsWithCommentsResource::class, CommentsResource::class]);
    }

    public function test_a_delete_that_items_go_with_asks_first_with_them(): void
    {
        $document = Document::query()->create(['name' => 'Report']);
        $comment = Comment::query()->create(['body' => 'First', 'document_uid' => $document->uid]);
        $arguments = ['resource' => 'documents', 'action' => 'delete', 'selection' => ['ids' => [$document->uid]], 'related' => ['comments' => [(string) $comment->id]]];

        $asked = $this->data($arguments);

        $this->assertSame('confirmation_required', $asked['status']);
        $this->assertSame([['id' => (string) $comment->id, 'title' => 'First']], $asked['preview']['related'][0]['items']);
        $this->assertSame(1, Document::query()->count());
        // The confirmation is for these related items only
        $this->assertSame(['confirmation'], array_keys($this->callTool([...$arguments, 'related' => [], 'confirmation' => $asked['confirmation']])->problem['errors'] ?? []));

        $result = $this->data([...$arguments, 'confirmation' => $asked['confirmation']]);

        $this->assertSame(1, $result['related'][0]['total']);
        $this->assertSame(['comments' => [(string) $comment->id]], $result['undo']['related']);
        $this->assertSame(0, Document::query()->count());
        $this->assertSame(0, Comment::query()->count());
    }

    public function test_a_delete_without_related_items_runs_at_once(): void
    {
        $document = Document::query()->create(['name' => 'Report']);

        $result = $this->data(['resource' => 'documents', 'action' => 'delete', 'selection' => ['ids' => [$document->uid]]]);

        $this->assertSame(['succeeded' => 1, 'failed' => 0, 'skipped' => 0], $result['summary']);
        $this->assertSame(0, Document::query()->count());
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function callTool(array $arguments): ToolResult
    {
        $user = new GenericUser(['id' => 1, 'name' => 'Ada', 'email' => 'ada@example.com']);
        $request = Request::create('/');
        $request->setUserResolver(fn (): GenericUser => $user);

        return $this->app->make(RunAction::class)->handle(new ToolCall($user, $arguments, $request, $this->agent));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function data(array $arguments): array
    {
        $result = $this->callTool($arguments);
        $this->assertFalse($result->isError(), (string) json_encode($result->problem));

        return $result->data ?? [];
    }
}

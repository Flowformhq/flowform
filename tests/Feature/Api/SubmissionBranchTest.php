<?php

declare(strict_types=1);

use App\Jobs\DispatchFormWebhook;
use App\Models\Field;
use App\Models\FieldType;
use App\Models\Form;
use App\Models\Step;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

function branchField(Step $step, string $code, bool $required = false): Field
{
    return $step->fields()->create([
        'form_id' => $step->form_id,
        'field_type_id' => FieldType::firstOrCreate(['name' => 'text'], ['component' => 'input'])->id,
        'code' => $code,
        'label' => ucfirst($code),
        'is_required' => $required,
    ]);
}

function branchRule(Step $step, Field $field, string $operator, ?string $value, ?Step $target = null, int $order = 0): void
{
    $step->branchingRules()->create([
        'depends_on_field_id' => $field->id,
        'operator' => $operator,
        'value' => $value,
        'action' => $target ? 'jump_to' : 'skip',
        'target_step_id' => $target?->id,
        'order' => $order,
    ]);
}

beforeEach(function () {
    $this->form = Form::create(['name' => 'Application', 'is_active' => true]);
    [$this->start, $this->details, $this->review, $this->finish] = collect([1, 3, 5, 7])
        ->map(fn (int $number) => $this->form->steps()->create(['title' => "Step {$number}", 'step_number' => $number]));
    $this->route = branchField($this->start, 'route', true);
    $this->base = '/api/v1/public/submissions';
});

test('the first matching jump wins and retreat returns to the step actually visited', function () {
    branchRule($this->start, $this->route, 'not_empty', null, $this->finish, 2);
    branchRule($this->start, $this->route, 'in', 'fast, express', $this->review, 1);
    $uuid = $this->postJson($this->base, ['form_uuid' => $this->form->uuid])->assertCreated()->json('data.uuid');
    $url = "{$this->base}/{$uuid}";

    $this->postJson("{$url}/values", ['values' => [['field_code' => 'route', 'value' => 'express']]])->assertOk();
    $this->postJson("{$url}/advance")->assertOk()->assertJsonPath('current_step', 5);
    $this->postJson("{$url}/advance")->assertOk()->assertJsonPath('current_step', 7);
    $this->postJson("{$url}/retreat")->assertOk()->assertJsonPath('current_step', 5);
    $this->postJson("{$url}/retreat")->assertOk()->assertJsonPath('current_step', 1);
    $this->postJson("{$url}/retreat")->assertUnprocessable();
});

test('a jump target and consecutive steps can be skipped and fall-through follows step number', function () {
    branchRule($this->start, $this->route, 'equals', 'fast', $this->details);
    branchRule($this->details, $this->route, 'equals', 'fast');
    branchRule($this->review, $this->route, 'equals', 'fast');
    $uuid = $this->postJson($this->base, ['form_uuid' => $this->form->uuid])->json('data.uuid');
    $url = "{$this->base}/{$uuid}";

    $this->postJson("{$url}/values", ['values' => [['field_code' => 'route', 'value' => 'fast']]])->assertOk();
    $this->postJson("{$url}/advance")->assertOk()->assertJsonPath('current_step', 7);
    $this->postJson("{$url}/retreat")->assertOk()->assertJsonPath('current_step', 1);
    $this->postJson("{$url}/values", ['values' => [['field_code' => 'route', 'value' => 'normal']]])->assertOk();
    $this->postJson("{$url}/advance")->assertOk()->assertJsonPath('current_step', 3);
});

test('a draft whose rules changed under it is brought back onto the current path', function () {
    branchRule($this->start, $this->route, 'equals', 'fast', $this->review);
    $uuid = $this->postJson($this->base, ['form_uuid' => $this->form->uuid])->json('data.uuid');
    $url = "{$this->base}/{$uuid}";
    $this->postJson("{$url}/values", ['values' => [['field_code' => 'route', 'value' => 'fast']]])->assertOk();
    $this->postJson("{$url}/advance")->assertOk()->assertJsonPath('current_step', 5);

    $this->start->branchingRules()->delete();
    $this->postJson("{$url}/retreat")->assertOk()->assertJsonPath('current_step', 1);
    $this->postJson("{$url}/retreat")->assertUnprocessable();
    $this->postJson("{$url}/advance")->assertOk()->assertJsonPath('current_step', 3);
});

test('a draft started before branching follows the current rules from its step', function () {
    $submission = Submission::create(['form_id' => $this->form->id, 'status' => 'draft', 'current_step' => 5]);
    $submission->values()->create(['field_id' => $this->route->id, 'value' => 'fast']);
    branchRule($this->start, $this->route, 'equals', 'fast', $this->review);
    $url = "{$this->base}/{$submission->uuid}";

    $this->postJson("{$url}/advance")->assertOk()->assertJsonPath('current_step', 7);
    $this->postJson("{$url}/retreat")->assertOk()->assertJsonPath('current_step', 5);
    $this->postJson("{$url}/retreat")->assertOk()->assertJsonPath('current_step', 1);
});

test('editing a completed submission keeps answers that are off its path', function () {
    $owner = User::factory()->create();
    $this->form->update(['user_id' => $owner->id]);
    branchField($this->details, 'details');
    branchRule($this->start, $this->route, 'equals', 'fast', $this->finish);
    $submission = Submission::create(['form_id' => $this->form->id, 'status' => 'completed', 'current_step' => 7, 'step_history' => [$this->start->id, $this->finish->id]]);
    Sanctum::actingAs($owner, ['*']);

    $this->postJson("/api/v1/submissions/{$submission->uuid}/values", ['values' => [
        ['field_code' => 'route', 'value' => 'fast'],
        ['field_code' => 'details', 'value' => 'kept'],
    ]])->assertOk()->assertJsonPath('data.values', ['route' => 'fast', 'details' => 'kept']);
});

test('advance and completion validate visible visited fields and discard hidden and off-path answers', function () {
    $hidden = branchField($this->start, 'private', true);
    $hidden->conditions()->create(['depends_on_field_id' => $this->route->id, 'action' => 'hide', 'operator' => 'equals', 'value' => 'fast']);
    branchField($this->details, 'skipped', true);
    $signature = branchField($this->finish, 'signature');
    $signature->conditions()->create(['depends_on_field_id' => $this->route->id, 'action' => 'require', 'operator' => 'not_empty']);
    branchRule($this->start, $this->route, 'equals', 'fast', $this->finish);
    $uuid = $this->postJson($this->base, ['form_uuid' => $this->form->uuid])->json('data.uuid');
    $url = "{$this->base}/{$uuid}";

    $this->postJson("{$url}/advance")->assertUnprocessable()->assertJsonValidationErrors(['route', 'private']);
    $this->postJson("{$url}/values", ['values' => [
        ['field_code' => 'private', 'value' => 'redacted'],
        ['field_code' => 'skipped', 'value' => 'ignored'],
        ['field_code' => 'route', 'value' => 'fast'],
    ]])->assertOk()->assertJsonPath('data.values', ['route' => 'fast']);
    $this->postJson("{$url}/advance")->assertOk()->assertJsonPath('current_step', 7);
    $this->patchJson($url, ['status' => 'completed'])->assertUnprocessable()->assertJsonValidationErrors('signature');
    $this->postJson("{$url}/values", ['values' => [['field_code' => 'signature', 'value' => '0']]])->assertOk();
    $this->patchJson($url, ['status' => 'completed'])->assertOk();
    expect(Submission::whereUuid($uuid)->firstOrFail()->values()->count())->toBe(2);
});

test('changing an earlier branch answer rewinds an invalid path and removes abandoned answers', function () {
    branchField($this->details, 'details');
    branchRule($this->start, $this->route, 'equals', 'fast', $this->finish);
    $uuid = $this->postJson($this->base, ['form_uuid' => $this->form->uuid])->json('data.uuid');
    $url = "{$this->base}/{$uuid}";
    $this->postJson("{$url}/values", ['values' => [['field_code' => 'route', 'value' => 'normal']]])->assertOk();
    $this->postJson("{$url}/advance")->assertOk()->assertJsonPath('current_step', 3);
    $this->postJson("{$url}/values", ['values' => [['field_code' => 'details', 'value' => 'old answer']]])->assertOk();
    $this->postJson("{$url}/values", ['values' => [['field_code' => 'route', 'value' => 'fast']]])
        ->assertOk()->assertJsonPath('data.current_step', 1)->assertJsonPath('data.values', ['route' => 'fast']);
    $this->postJson("{$url}/advance")->assertOk()->assertJsonPath('current_step', 7);
});

test('MCP wizard submissions validate and store only answers on the evaluated branch', function () {
    $owner = User::factory()->create();
    $this->form->update(['user_id' => $owner->id, 'is_encrypted' => true, 'webhook_url' => 'https://example.com/hook']);
    branchField($this->details, 'details', true);
    branchField($this->finish, 'signature', true);
    branchField($this->finish, 'guests', true);
    $hidden = branchField($this->finish, 'private', true);
    $hidden->conditions()->create(['depends_on_field_id' => $this->route->id, 'action' => 'hide', 'operator' => 'equals', 'value' => 'fast']);
    branchRule($this->start, $this->route, 'equals', 'fast', $this->finish);
    Queue::fake();
    Sanctum::actingAs($owner, ['*']);
    $call = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
        'name' => 'submit_form',
        'arguments' => ['form_slug' => $this->form->slug, 'data' => ['route' => 'fast', 'details' => 'ignored', 'private' => 'hidden', 'guests' => 0]],
    ]];

    $this->postJson('/api/v1/mcp', $call)->assertOk()->assertJsonPath('result.isError', true);
    expect(Submission::count())->toBe(0);
    Queue::assertNothingPushed();
    $call['params']['arguments']['data']['signature'] = 'Alice';
    $this->postJson('/api/v1/mcp', $call)->assertOk()->assertJsonMissingPath('result.isError');
    $submission = Submission::sole();
    $expected = ['route' => 'fast', 'guests' => 0, 'signature' => 'Alice'];
    expect($submission->data)->toEqual($expected)
        ->and($submission->data['guests'])->toBe(0)
        ->and($submission->getRawOriginal('data'))->not->toContain('Alice')
        ->and($submission->current_step)->toBe(7)
        ->and($submission->step_history)->toBe([$this->start->id, $this->finish->id])
        ->and($submission->is_encrypted)->toBeTrue();
    Queue::assertPushed(DispatchFormWebhook::class, fn (DispatchFormWebhook $job) => $job->payload === $submission->data);
});

test('MCP wizard submissions reject non-array data', function (mixed $data) {
    $owner = User::factory()->create();
    $this->form->update(['user_id' => $owner->id]);
    $this->route->update(['is_required' => false]);
    Sanctum::actingAs($owner, ['*']);
    $call = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
        'name' => 'submit_form',
        'arguments' => ['form_slug' => $this->form->slug, 'data' => $data],
    ]];

    $this->postJson('/api/v1/mcp', $call)->assertOk()->assertJsonPath('result.isError', true);
    expect(Submission::count())->toBe(0);
})->with([[null], ['scalar']]);

test('submission details expose the projected step path and whether the current step is the last one', function () {
    branchRule($this->details, $this->route, 'equals', 'short');
    branchRule($this->finish, $this->route, 'equals', 'short');
    $uuid = $this->postJson($this->base, ['form_uuid' => $this->form->uuid])->assertCreated()->json('data.uuid');
    $url = "{$this->base}/{$uuid}";

    $this->getJson($url)->assertOk()
        ->assertJsonPath('data.step_path', [1, 3, 5, 7])
        ->assertJsonPath('data.is_last_step', false)
        ->assertJsonPath('data.progress_percentage', 25);

    $this->postJson("{$url}/values", ['values' => [['field_code' => 'route', 'value' => 'short']]])->assertOk()
        ->assertJsonPath('data.step_path', [1, 5])
        ->assertJsonPath('data.is_last_step', false)
        ->assertJsonPath('data.progress_percentage', 50);

    $this->postJson("{$url}/advance")->assertOk()->assertJsonPath('current_step', 5);
    $this->getJson($url)->assertOk()
        ->assertJsonPath('data.step_path', [1, 5])
        ->assertJsonPath('data.is_last_step', true)
        ->assertJsonPath('data.progress_percentage', 100);
    $this->postJson("{$url}/advance")->assertUnprocessable();
});

test('submission details for a form without steps have an empty path on its last step', function () {
    $form = Form::create(['name' => 'Single page', 'is_active' => true]);
    $uuid = $this->postJson($this->base, ['form_uuid' => $form->uuid])->assertCreated()->json('data.uuid');

    $this->getJson("{$this->base}/{$uuid}")->assertOk()
        ->assertJsonPath('data.step_path', [])
        ->assertJsonPath('data.is_last_step', true);
});

test('a draft started before branching reports the path for the current rules', function () {
    $submission = Submission::create(['form_id' => $this->form->id, 'status' => 'draft', 'current_step' => 5]);
    $submission->values()->create(['field_id' => $this->route->id, 'value' => 'fast']);
    branchRule($this->start, $this->route, 'equals', 'fast', $this->review);

    $this->getJson("{$this->base}/{$submission->uuid}")->assertOk()
        ->assertJsonPath('data.step_path', [1, 5, 7])
        ->assertJsonPath('data.is_last_step', false)
        ->assertJsonPath('data.progress_percentage', 67);
});

test('submissions that are no longer drafts have no step path', function () {
    $owner = User::factory()->create();
    $this->form->update(['user_id' => $owner->id]);
    $submission = Submission::create(['form_id' => $this->form->id, 'status' => 'completed', 'current_step' => 7, 'step_history' => [$this->start->id, $this->finish->id]]);
    Sanctum::actingAs($owner, ['*']);

    $this->getJson("/api/v1/submissions/{$submission->uuid}")->assertOk()
        ->assertJsonPath('data.step_path', null)
        ->assertJsonPath('data.is_last_step', null)
        ->assertJsonPath('data.progress_percentage', 100);
});

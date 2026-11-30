<?php

declare(strict_types=1);

use App\Actions\CreateIssueAction;
use App\Enums\IssueType;
use App\Models\Project;

it('moves a card to another epic by dragging and puts it back with Undo', function () {
    $project = Project::factory()->create(['key' => 'WEB', 'name' => 'Website']);
    $user = member($project);
    $create = new CreateIssueAction;
    $checkout = $create->handle($project, 'Checkout redesign', IssueType::Feature);
    $search = $create->handle($project, 'Search improvements', IssueType::Feature);
    $card = $create->handle($project, 'Fix footer links', IssueType::Fix, parent: $checkout);
    $create->handle($project, 'Fuzzy matching', IssueType::Feature, parent: $search);

    $this->actingAs($user);
    $cardSelector = 'a[draggable="true"]:has-text("Fix footer links")';

    $page = visit('/issues/board')
        ->assertSeeIn($cardSelector, 'Checkout redesign')
        ->drag($cardSelector, '[data-test="epic-row"]:has-text("Search improvements")')
        ->assertSee("{$card->identifier} added to Search improvements")
        ->assertSeeIn($cardSelector, 'Search improvements');

    expect($card->refresh()->parent_id)->toBe($search->id);

    $page->click('Undo')
        ->assertSeeIn($cardSelector, 'Checkout redesign')
        ->assertDontSeeIn($cardSelector, 'Search improvements')
        ->assertNoJavascriptErrors();

    expect($card->refresh()->parent_id)->toBe($checkout->id);
});

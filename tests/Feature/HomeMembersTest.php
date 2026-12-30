<?php

use App\Models\User;
use App\Models\Workspace;
use Inertia\Testing\AssertableInertia as Assert;

test('on the next dashboard, Home lists the workspace’s people by name, without service accounts', function () {
    $workspace = Workspace::factory()->create();
    $owner = $workspace->owner;
    $owner->forceFill(['dashboard_design' => 'next', 'name' => 'Zoe Owner'])->save();

    $workspace->members()->attach(User::factory()->create(['name' => 'Ada Member']), ['role' => 'member']);
    $robot = User::factory()->create(['name' => 'Bot Account']);
    $robot->forceFill(['service_for_workspace_id' => $workspace->id])->save();
    $workspace->members()->attach($robot, ['role' => 'member']);
    User::factory()->create(['name' => 'Someone Else']);

    $this->actingAs($owner)->get($workspace->url().'/')->assertInertia(fn (Assert $page) => $page
        ->component('workspace/Home')
        ->where('members.total', 2)
        ->count('members.people', 2)
        ->where('members.people.0.name', 'Ada Member')
        ->where('members.people.1.name', 'Zoe Owner')
        ->where('infra', null));
});

test('only six people are listed by name, and the rest are counted', function () {
    $workspace = Workspace::factory()->create();
    $workspace->owner->forceFill(['dashboard_design' => 'next'])->save();

    foreach (User::factory()->count(7)->create() as $user) {
        $workspace->members()->attach($user, ['role' => 'member']);
    }

    $this->actingAs($workspace->owner)->get($workspace->url().'/')->assertInertia(fn (Assert $page) => $page
        ->where('members.total', 8)
        ->count('members.people', 6));
});

test('the classic and new dashboards don’t load the people for Home', function (?string $design) {
    $workspace = Workspace::factory()->create();
    $workspace->owner->forceFill(['dashboard_design' => $design])->save();

    $this->actingAs($workspace->owner)->get($workspace->url().'/')->assertInertia(fn (Assert $page) => $page
        ->where('members', null));
})->with([null, 'new']);

<?php

test('the app gets the community server invite', function () {
    config(['services.discord.invite_url' => 'https://discord.gg/example']);

    $this->get('/')->assertInertia(fn ($page) => $page->where('discordInvite', 'https://discord.gg/example'));
});

test('without an invite the app gets none, and shows no link', function () {
    config(['services.discord.invite_url' => null]);

    $this->get('/')->assertInertia(fn ($page) => $page->where('discordInvite', null));
});

test('the server is called new until its end day, included', function () {
    config(['services.discord.invite_new_until' => '2027-01-31']);

    $this->travelTo('2027-01-31 23:00');
    $this->get('/')->assertInertia(fn ($page) => $page->where('discordInviteNew', true));

    $this->travelTo('2027-02-01 00:30');
    $this->get('/')->assertInertia(fn ($page) => $page->where('discordInviteNew', false));
});

test('without an end day the server is never called new', function () {
    config(['services.discord.invite_new_until' => null]);

    $this->get('/')->assertInertia(fn ($page) => $page->where('discordInviteNew', false));
});

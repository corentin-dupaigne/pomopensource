<?php

test('the app gets the community server invite', function () {
    config(['services.discord.invite_url' => 'https://discord.gg/example']);

    $this->get('/')->assertInertia(fn ($page) => $page->where('discordInvite', 'https://discord.gg/example'));
});

test('without an invite the app gets none, and shows no link', function () {
    config(['services.discord.invite_url' => null]);

    $this->get('/')->assertInertia(fn ($page) => $page->where('discordInvite', null));
});

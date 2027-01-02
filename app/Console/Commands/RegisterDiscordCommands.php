<?php

namespace App\Console\Commands;

use App\Services\DiscordBot;
use Illuminate\Console\Command;

class RegisterDiscordCommands extends Command
{
    protected $signature = 'discord:register-commands {guilds?* : Servers to set them in; the pomopensource server by default}';

    protected $description = 'Set the bot\'s slash commands, such as /goal';

    public const COMMANDS = [[
        'name' => 'goal',
        'description' => 'Set a focus goal, or see how yours is going',
        'contexts' => [0],
        'options' => [
            ['type' => 10, 'name' => 'hours', 'description' => 'Hours of focus to reach', 'min_value' => 0.25, 'max_value' => 168],
            ['type' => 3, 'name' => 'period', 'description' => 'Today by default', 'choices' => [
                ['name' => 'today', 'value' => 'day'],
                ['name' => 'this week', 'value' => 'week'],
            ]],
            ['type' => 3, 'name' => 'what', 'description' => 'What you will work on', 'max_length' => 80],
        ],
    ]];

    public function handle(DiscordBot $bot): int
    {
        $guilds = $this->argument('guilds') ?: [config('services.discord.community_guild_id')];
        foreach ($guilds as $guild) {
            $bot->setCommands($guild, self::COMMANDS);
            $this->info("Commands set in {$guild}.");
        }

        return self::SUCCESS;
    }
}

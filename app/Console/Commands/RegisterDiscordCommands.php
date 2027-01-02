<?php

namespace App\Console\Commands;

use App\Services\DiscordBot;
use Illuminate\Console\Command;

class RegisterDiscordCommands extends Command
{
    protected $signature = 'discord:register-commands {guilds?* : Servers to set them in; the pomopensource server by default}';

    protected $description = 'Set the bot\'s slash commands: /goal and /status';

    public const COMMANDS = [
        [
            'name' => 'goal',
            'description' => 'Set a focus goal for today or this week',
            'contexts' => [0],
            'options' => [
                ['type' => 10, 'name' => 'hours', 'description' => 'Hours of focus to reach', 'required' => true, 'min_value' => 0.25, 'max_value' => 168],
                ['type' => 3, 'name' => 'period', 'description' => 'Today or this week', 'required' => true, 'choices' => [
                    ['name' => 'today', 'value' => 'day'],
                    ['name' => 'this week', 'value' => 'week'],
                ]],
                ['type' => 3, 'name' => 'what', 'description' => 'Optional: what you will work on', 'max_length' => 80],
            ],
        ],
        [
            'name' => 'status',
            'description' => 'See how your focus goals are going',
            'contexts' => [0],
        ],
    ];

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

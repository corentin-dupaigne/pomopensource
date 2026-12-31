<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class HomeController extends Controller
{
    public function __invoke()
    {
        $projects = [];

        if (Auth::check()) {
            $projects = Auth::user()->suggestedSubjects()->get();
        }

        return Inertia::render('App', [
            'projects' => $projects,
            'isAuthenticated' => Auth::check(),
            'subjectsNotice' => (bool) Auth::user()?->show_subjects_notice,
            'discordClientId' => config('services.discord.client_id'),
            'discordInvite' => config('services.discord.invite_url'),
            'discordInviteNew' => $this->inviteIsNew(),
        ]);
    }

    // The community server is still new: the app says so next to its link.
    private function inviteIsNew(): bool
    {
        $until = config('services.discord.invite_new_until');

        return $until && now()->lte(Carbon::parse($until)->endOfDay());
    }
}

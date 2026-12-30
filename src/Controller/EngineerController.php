<?php

declare(strict_types=1);

namespace App\Controller;

use App\Http\Request;
use App\Security\Authorize;
use App\Service\RaceEngineerService;
use App\Support\RaceSettings;

final readonly class EngineerController
{
    public function __construct(
        private RaceEngineerService $engineer,
        private Authorize $authorize,
    ) {
    }

    public function setObjective(Request $request): void
    {
        $user = $this->authorize->requireAdmin();
        $season = (string) $request->post('season');
        $objective = (string) $request->post('objective');

        if (ctype_digit($season)) {
            $this->engineer->pin((int) $user['id'], (int) $season, $objective);
        }

        header('Location: /engineer');
        exit;
    }

    public function setChoice(Request $request): void
    {
        $user = $this->authorize->requireAdmin();
        $season = (string) $request->post('season');
        $race = (string) $request->post('race');

        $item = (string) $request->post('item');
        $choice = (string) $request->post('choice');

        if (ctype_digit($season) && ctype_digit($race)) {
            $this->engineer->choose((int) $user['id'], (int) $season, (int) $race, $item, $choice);
            // A slider left at 0 before the choice is not a wish for a session of 0 laps.
            if (
                $item === 'testing' && $choice === 'do'
                && RaceSettings::remembered($_SESSION, RaceSettings::TRAINING_LAPS) === 0
            ) {
                RaceSettings::forget($_SESSION, RaceSettings::TRAINING_LAPS);
            }
        }

        header('Location: /engineer');
        exit;
    }
}

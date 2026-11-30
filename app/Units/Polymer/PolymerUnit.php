<?php
declare(strict_types=1);

/**
 * A1 Polymer — uPVC and PVC pipes, fittings, valves and water pumps.
 *
 * The one operating unit whose sales feed arrives day by day rather
 * than as a single dated row per month. Nothing here says so: the
 * grain is measured from the rows themselves in
 * DailySalesService::feedGrain(), which is the better answer, because
 * it follows the unit if it ever changes how it files.
 */
final class PolymerUnit extends UnitProfile
{
    public function code(): string
    {
        return 'A1POLYMER';
    }

    public function brandDefaults(): array
    {
        return [
            'about'    => 'A1 Polymer makes uPVC and PVC pipes and fittings, boring pipes, SWR pipes, valves and water pumps for homes, buildings and farms across Bangladesh.',
            'voice'    => 'Trustworthy and practical; speaks to plumbers, engineers, builders and home owners.',
            'hashtags' => '#A1Polymer #Anwars',
        ];
    }
}

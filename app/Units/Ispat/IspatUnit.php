<?php
declare(strict_types=1);

/**
 * Anwar Ispat — steel re-bars (MS rod) for construction.
 */
final class IspatUnit extends UnitProfile
{
    public function code(): string
    {
        return 'ANISPAT';
    }

    public function brandDefaults(): array
    {
        return [
            'about'    => 'Anwar Ispat makes steel re-bars (MS rod) for construction in Bangladesh -- "Strongest steel since 1978".',
            'voice'    => 'Confident and strong; speaks to engineers, contractors and home builders.',
            'hashtags' => '#AnwarIspat #Anwars',
        ];
    }
}

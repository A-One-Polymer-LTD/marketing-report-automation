<?php
declare(strict_types=1);

/**
 * Anwar Cement — cement for houses, buildings and infrastructure.
 */
final class CementUnit extends UnitProfile
{
    public function code(): string
    {
        return 'ANCEMENT';
    }

    public function brandDefaults(): array
    {
        return [
            'about'    => 'Anwar Cement makes cement for houses, buildings and infrastructure in Bangladesh.',
            'voice'    => 'Strong, dependable, proud of building the nation.',
            'hashtags' => '#AnwarCement #Anwars',
        ];
    }
}

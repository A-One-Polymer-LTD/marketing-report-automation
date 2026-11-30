<?php
declare(strict_types=1);

/**
 * Anwar Cement Sheet — corrugated cement roofing sheets.
 *
 * The only unit with product lines today: Cement Sheet and Anwar Dura
 * Roof are filed, budgeted and reported separately. That split is not
 * declared here either -- the lines are rows in sbu_lines, read by
 * ProductLine -- so a second unit gaining lines needs rows and no
 * code. The hashtags below are the one place Dura Roof is named in
 * code, because the brand is editorial, not structural.
 */
final class CementSheetUnit extends UnitProfile
{
    public function code(): string
    {
        return 'ANSHEET';
    }

    public function brandDefaults(): array
    {
        return [
            'about'    => 'Anwar Cement Sheet makes corrugated cement roofing sheets, including the Anwar Dura Roof brand, for homes, factories and farms in Bangladesh.',
            'voice'    => 'Warm and dependable; speaks to rural and urban home builders.',
            'hashtags' => '#AnwarCementSheet #DuraRoof #Anwars',
        ];
    }
}

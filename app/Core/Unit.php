<?php
declare(strict_types=1);

/**
 * Finds the profile for a business unit.
 *
 * Sbu answers "which unit is this request" and scopes every query to
 * it. This answers the narrower question "what does that unit declare
 * about itself", and is the only place that maps an sbu.code onto a
 * class in app/Units.
 *
 * It returns null rather than throwing when there is no profile, and
 * every caller is written to cope. Three reasons, all of which have
 * happened to this codebase before:
 *
 *   - Head Office is a unit with no profile by design.
 *   - A fifth operating unit will exist as an sbu row before anybody
 *     writes its folder, and the app has to keep working in between.
 *   - A unit's profile is editorial defaults. Missing ones cost a
 *     sentence of starting text, which is not worth a 500.
 *
 * Fails soft, in other words, where Sbu::id() fails closed -- because
 * getting this wrong shows somebody slightly worse placeholder copy,
 * while getting the unit wrong shows them another company's numbers.
 */
final class Unit
{
    /**
     * sbu.code => the class in app/Units that speaks for it.
     *
     * Listed rather than guessed from the code. A naming rule
     * ('ANSHEET' -> 'AnsheetUnit') would read worse at every call site
     * than the folder names the four units are actually known by, and
     * would break the day a unit is renamed in the sbu table -- which
     * is a label, not a structural change, and should not move files.
     */
    private const PROFILES = [
        'A1POLYMER' => 'PolymerUnit',
        'ANCEMENT'  => 'CementUnit',
        'ANSHEET'   => 'CementSheetUnit',
        'ANISPAT'   => 'IspatUnit',
    ];

    /** @var array<string, UnitProfile|null> */
    private static array $made = [];

    /** The profile for a code, or null if that unit declares nothing. */
    public static function forCode(string $code): ?UnitProfile
    {
        $code = strtoupper(trim($code));

        if (array_key_exists($code, self::$made)) {
            return self::$made[$code];
        }

        $class = self::PROFILES[$code] ?? null;

        /* class_exists lets the autoloader look, and lets a missing
           folder be an absence rather than a fatal error -- the same
           judgement BaseChangeService is loaded with. */
        if ($class === null || !class_exists($class)) {
            return self::$made[$code] = null;
        }

        $profile = new $class();

        return self::$made[$code] = $profile instanceof UnitProfile ? $profile : null;
    }

    /** The profile for the unit this request belongs to, if it has one. */
    public static function current(): ?UnitProfile
    {
        $id = Sbu::idOrNull();

        if ($id === null || $id === Sbu::HEAD_OFFICE) {
            return null;
        }

        return self::forCode((string)((Sbu::find($id) ?? [])['code'] ?? ''));
    }

    /** The profile for one unit id, for the group reports that walk all four. */
    public static function forSbu(int $sbu): ?UnitProfile
    {
        return self::forCode((string)((Sbu::find($sbu) ?? [])['code'] ?? ''));
    }

    /** Every code that has a profile, for the System check page. */
    public static function codes(): array
    {
        return array_keys(self::PROFILES);
    }

    /** For tests. */
    public static function reset(): void
    {
        self::$made = [];
    }
}

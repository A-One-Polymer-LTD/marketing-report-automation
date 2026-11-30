<?php
declare(strict_types=1);

/**
 * What one business unit declares about itself in code.
 *
 * Most of what separates the four units is already data, and
 * deliberately so: the name, logo, accent and code prefix are columns
 * on the sbu row; the product lines are rows in sbu_lines; the weekly
 * report's recipients are an .env key derived from the unit's own
 * code. None of that belongs here. A unit added next year should need
 * a row, not a class.
 *
 * What is left is the handful of facts that are genuinely editorial --
 * true of the business rather than of its data -- and that had nowhere
 * to live but a match on sbu.code inside a shared service. There was
 * one such match, in DigitalAI::brand(), carrying each unit's starting
 * description, tone of voice and hashtags. A shared service asking
 * "which company am I?" is the shape this class exists to remove.
 *
 * So: a unit folder holds what is true of that unit and of no other.
 * Everything a query can answer stays in the database, and everything
 * all four units do identically stays in Domain/.
 *
 * Head Office has no profile. It owns no business rows and publishes
 * nothing, so there is nothing for it to declare -- Unit::current()
 * returns null for it, and callers fall back the way they did before.
 */
abstract class UnitProfile
{
    /** The sbu.code this profile answers for: A1POLYMER, ANSHEET ... */
    abstract public function code(): string;

    /**
     * The starting brand notes for the Digital Marketing AI.
     *
     * Starting text only. Once a unit's team saves its own notes in
     * Setup they live in dm_brand and override every one of these --
     * which is why this is a default and not a setting. It exists so a
     * unit that has never opened Setup still gets copy written about
     * the right company rather than an empty prompt.
     *
     * @return array{about:string,voice:string,hashtags:string}
     */
    abstract public function brandDefaults(): array;

    /**
     * The prefix on this unit's own copies of the domain classes.
     *
     * Polymer's activity logic is the class PolymerActivityService, in
     * app/Units/Polymer/Domain/Activity. The autoloader puts that in
     * front of the shared ActivityService for a Polymer session, so
     * every existing call site reaches this unit's copy without being
     * rewritten.
     *
     * Derived from the profile's own class name -- PolymerUnit gives
     * 'Polymer' -- rather than declared, so the prefix and the folder
     * cannot drift apart by being edited in only one place.
     */
    public function classPrefix(): string
    {
        $class = static::class;

        return str_ends_with($class, 'Unit')
            ? substr($class, 0, -4)
            : $class;
    }

    /**
     * The .env key holding this unit's weekly report recipients.
     *
     * Derived from the code, because that is the convention the keys
     * already follow: REPORT_TO_A1POLYMER, REPORT_TO_ANSHEET. Kept as
     * a method rather than a constant so a unit whose key ever has to
     * differ can say so in its own folder instead of forcing a special
     * case into the reporting code.
     */
    public function reportRecipientKey(): string
    {
        return 'REPORT_TO_' . (string)preg_replace(
            '/[^A-Z0-9]/',
            '',
            strtoupper($this->code())
        );
    }
}

<?php

namespace App\Support;

/**
 * Says which web-size copies of site photos are on this server's disk,
 * for one Topside answer (docs/app-api/TOPSIDE.md, "Photos").
 *
 * A photo is only sent when its copy is on disk. Asking the disk about
 * one file at a time is fine for a handful, but a trips answer carries
 * photos for every site its trips name, and on a shared disk each
 * question can take milliseconds. So:
 *
 *   - the first few questions ask the disk about that one file;
 *   - after that, each folder (web, web/thumb) is listed once and every
 *     later question is answered from the list.
 *
 * One site's detail therefore never lists a folder, and a large answer
 * costs a fixed number of single checks plus two listings, however many
 * photos it has.
 *
 * Make a new one for each answer and let it go afterwards: it remembers
 * what it listed, so one kept between requests would miss new uploads.
 * The controller asks the container for it, which hands out a new one
 * every time.
 */
class TopsidePhotoFolders
{
    /**
     * How many files are asked about one by one before the folders are
     * listed instead. 24 is one site's detail: 12 photos, two sizes each.
     */
    public const CHECKS_BEFORE_LISTING = 24;

    private int $checksBeforeListing;

    private int $singleChecks = 0;

    /** @var array<string, array<string|int, true>> folder => the names in it */
    private array $listed = [];

    public function __construct(int $checksBeforeListing = self::CHECKS_BEFORE_LISTING)
    {
        $this->checksBeforeListing = $checksBeforeListing;
    }

    /**
     * Is there a copy called $name ("171536855_dan-5.webp") in this
     * variant's folder ('web' or 'web/thumb', see SitePhoto::SIZES)?
     *
     * Names are compared exactly, capitals included, as the disk itself
     * does on this host. Every copy SitePhoto makes ends in ".webp", so
     * any other name is "no" without looking: that keeps the folders that
     * sit inside web (thumb, share) from ever counting as a copy.
     */
    public function has(string $variant, string $name): bool
    {
        if (!isset(SitePhoto::SIZES[$variant]) || !str_ends_with($name, '.webp')) {
            return false;
        }
        $folder = public_path('assets/' . SitePhoto::DIR . '/' . $variant);

        if (!isset($this->listed[$folder])) {
            if ($this->singleChecks < $this->checksBeforeListing) {
                $this->singleChecks++;
                return $this->isFile($folder . '/' . $name);
            }
            $this->listed[$folder] = array_fill_keys($this->namesIn($folder), true);
        }

        return isset($this->listed[$folder][$name]);
    }

    /** One question to the disk about one file. */
    protected function isFile(string $path): bool
    {
        return is_file($path);
    }

    /**
     * Every name in a folder, in one read. Nothing when the folder is not
     * there, which is the same answer as "no copy".
     *
     * @return array<int, string>
     */
    protected function namesIn(string $folder): array
    {
        $names = is_dir($folder) ? scandir($folder, SCANDIR_SORT_NONE) : false;
        return $names === false ? [] : $names;
    }
}

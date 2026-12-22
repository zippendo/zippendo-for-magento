<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Model;

/**
 * The module's release version, kept in the module itself so a store installed from the release zip, which has no
 * Composer metadata, still says which version it runs: every request to Zippendo carries it in its User-Agent.
 * Composer reads the version from the repository's tag, so composer.json names none; a release refuses a tag that
 * differs from this constant.
 */
class ModuleVersion
{
    public const VERSION = '0.1.0';
}

<?php

namespace App\Console\Commands;

use App\Operations\SchoolLogo;

/** The school's crest, on the login page and the printed reports: preview, then apply with the digest. */
class SchoolLogoCommand extends SchoolImageCommand
{
    protected $signature = 'kubo:school-logo
        {file? : A PNG, JPG or WebP of the school crest}
        {--remove : Take the crest away}
        {--apply : Apply the change; needs --digest from the preview}
        {--digest= : The digest the preview printed}
        {--by= : Who applies it, kept on the receipt}
        {--approval= : The approval this apply carries out, kept on the receipt}
        {--json : Print JSON}';

    protected $description = 'Preview or set the school crest on the login page and the reports (preview first, then apply with its digest).';

    protected function operation(): string
    {
        return SchoolLogo::class;
    }

    protected function key(): string
    {
        return 'school-logo';
    }
}

<?php

namespace App\Console\Commands;

use App\Operations\SchoolPhoto;

/** The school's photo on the login page: preview, then apply with the digest. */
class SchoolPhotoCommand extends SchoolImageCommand
{
    protected $signature = 'kubo:school-photo
        {file? : A JPG, PNG or WebP photo of the school}
        {--remove : Take the photo away}
        {--apply : Apply the change; needs --digest from the preview}
        {--digest= : The digest the preview printed}
        {--by= : Who applies it, kept on the receipt}
        {--approval= : The approval this apply carries out, kept on the receipt}
        {--json : Print JSON}';

    protected $description = 'Preview or set the school photo on the login page (preview first, then apply with its digest).';

    protected function operation(): string
    {
        return SchoolPhoto::class;
    }

    protected function key(): string
    {
        return 'school-photo';
    }
}

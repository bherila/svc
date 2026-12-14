<?php

namespace App\Services\Requests\Files;

use App\Models\ClientRequestFile;

/**
 * What the uploader does next for one declared file: one signed PUT, or a
 * multipart upload of `partCount` parts of `partSize` bytes whose URLs it asks
 * for as it goes. Exactly one of the two is set while the file is open;
 * neither, for a file a repeated declaration finds already settled.
 */
final readonly class DeclaredUpload
{
    public function __construct(
        public ClientRequestFile $file,
        public ?SignedTransfer $transfer,
        public ?int $partSize,
        public ?int $partCount,
    ) {}
}

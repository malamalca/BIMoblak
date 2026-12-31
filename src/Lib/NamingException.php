<?php
declare(strict_types=1);

namespace App\Lib;

/**
 * The document stays registered, so its number and classification can be corrected on the card.
 */
class NamingException extends StorageException
{
    /**
     * Keep the document to open for the correction.
     */
    public function __construct(string $message, public readonly string $documentId)
    {
        parent::__construct($message);
    }
}

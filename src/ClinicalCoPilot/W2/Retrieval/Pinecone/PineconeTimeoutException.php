<?php

/**
 * PineconeTimeoutException - typed timeout failure for Pinecone calls.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalCoPilot\W2\Retrieval\Pinecone;

final class PineconeTimeoutException extends PineconeException
{
    public function __construct(
        string $message = 'Pinecone request timed out',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, '', null, $previous);
    }
}

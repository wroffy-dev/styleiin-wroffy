<?php

namespace Wroffy\Connector;

class ConnectorException extends \RuntimeException
{
    /** @var string Machine-readable error from the portal, e.g. "domain_limit". */
    private $errorCode;

    public function __construct(string $errorCode, string $message = '', int $httpStatus = 0)
    {
        $this->errorCode = $errorCode;
        parent::__construct($message !== '' ? $message : $errorCode, $httpStatus);
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }
}

<?php

namespace HalimJr\AssetMinifierBundle\Exception;

class EsbuildTimeoutException extends \RuntimeException
{
    public function __construct(float $timeout, ?\Throwable $previous = null)
    {
        parent::__construct(sprintf('esbuild did not finish within %d seconds.', $timeout), 0, $previous);
    }
}

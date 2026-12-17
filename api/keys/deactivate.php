<?php

declare(strict_types=1);


/************************************************************************
 *
 * 3DTilesNederland API Key Deactivation
 *
 ************************************************************************/

require_once __DIR__ . '/../../lib/ApiKeyStatusRequest.php';

ApiKeyStatusRequest::handle('deactivate');
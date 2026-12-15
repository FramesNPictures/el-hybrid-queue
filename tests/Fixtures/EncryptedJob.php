<?php

namespace FNP\ElHybridQueue\Tests\Fixtures;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;

class EncryptedJob extends TestJob implements ShouldBeEncrypted {}

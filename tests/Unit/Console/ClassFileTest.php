<?php

namespace Panneau\Tests\Unit\Console;

use Panneau\Console\ClassFile;
use PHPUnit\Framework\TestCase;

class ClassFileTest extends TestCase
{
    private const CONTRACT = 'Laravel\\Passkeys\\Contracts\\PasskeyUser';

    private const TRAIT = 'Laravel\\Passkeys\\PasskeyAuthenticatable';

    public function test_it_imports_the_names_and_keeps_the_rest(): void
    {
        $file = new ClassFile(<<<'PHP'
            <?php

            namespace App\Models;

            use Illuminate\Contracts\Auth\MustVerifyEmail;
            use Illuminate\Foundation\Auth\User as Authenticatable;

            class User extends Authenticatable implements MustVerifyEmail
            {
                // Its traits
                use HasFactory, Notifiable;

                protected $hidden = ['password'];
            }
            PHP, 'App\\Models\\User');

        $this->assertTrue($file->implement(self::CONTRACT));
        $this->assertTrue($file->useTrait(self::TRAIT));

        $this->assertSame(<<<'PHP'
            <?php

            namespace App\Models;

            use Illuminate\Contracts\Auth\MustVerifyEmail;
            use Illuminate\Foundation\Auth\User as Authenticatable;
            use Laravel\Passkeys\Contracts\PasskeyUser;
            use Laravel\Passkeys\PasskeyAuthenticatable;

            class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
            {
                // Its traits
                use HasFactory, Notifiable;
                use PasskeyAuthenticatable;

                protected $hidden = ['password'];
            }
            PHP, $file->code());
    }

    public function test_names_already_there_change_nothing(): void
    {
        $code = <<<'PHP'
            <?php

            namespace App\Models;

            use Laravel\Passkeys\{PasskeyAuthenticatable};

            class User implements \Laravel\Passkeys\Contracts\PasskeyUser
            {
                use PasskeyAuthenticatable;
            }
            PHP;
        $file = new ClassFile($code, 'App\\Models\\User');

        $this->assertFalse($file->implement(self::CONTRACT));
        $this->assertFalse($file->useTrait(self::TRAIT));
        $this->assertSame($code, $file->code());
    }

    public function test_a_short_name_taken_by_another_class_is_fully_qualified(): void
    {
        $file = new ClassFile(<<<'PHP'
            <?php

            namespace App\Models;

            use App\Contracts\PasskeyUser;

            class User implements PasskeyUser
            {
            }
            PHP, 'App\\Models\\User');

        $this->assertTrue($file->implement(self::CONTRACT));
        $this->assertStringContainsString('class User implements PasskeyUser, \\Laravel\\Passkeys\\Contracts\\PasskeyUser', $file->code());
        $this->assertStringNotContainsString('use Laravel', $file->code());
    }
}

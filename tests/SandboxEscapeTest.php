<?php
    use PHPSandbox\Error;
    use PHPSandbox\PHPSandbox;
    use PHPUnit\Framework\TestCase;

    error_reporting(E_ALL);

    class SandboxEscapeTest extends TestCase {
        /**
         * Default constructor must not let sandboxed code read the live registry.
         */
        public function testDefaultConfigRejectsSandboxRegistryAccess(){
            $this->expectException(Error::class);
            $this->expectExceptionCode(Error::SANDBOX_ACCESS_ERROR);
            $sandbox = new PHPSandbox();
            $sandbox->execute(<<<'CODE'
<?php
return self::$sandboxes;
CODE
            );
        }

        /**
         * static:: and parent:: are the same closure scope as self::.
         */
        public function testDefaultConfigRejectsStaticAndParentScope(){
            $sandbox = new PHPSandbox();
            foreach(['static', 'parent'] as $keyword){
                try {
                    $sandbox->execute('<?php return ' . $keyword . '::$sandboxes;');
                    $this->fail($keyword . '::$sandboxes was accepted');
                } catch(Error $error){
                    $this->assertSame(Error::SANDBOX_ACCESS_ERROR, $error->getCode(), $keyword);
                }
            }
        }

        /**
         * Reaching an instance and dispatching a function must not bypass the function policy.
         * Uses strlen, not a shell function, so a failed fix cannot execute commands.
         */
        public function testDefaultConfigRejectsCallFuncViaRegistry(){
            $this->expectException(Error::class);
            $this->expectExceptionCode(Error::SANDBOX_ACCESS_ERROR);
            $sandbox = new PHPSandbox();
            $sandbox->execute(<<<'CODE'
<?php
foreach (self::$sandboxes as $s) {
    $s->call_func("strlen", "x");
}
CODE
            );
        }

        /**
         * Documented callable form is parsed into the same scoped closure.
         */
        public function testClosureFormRejectsSandboxRegistryAccess(){
            $this->expectException(Error::class);
            $this->expectExceptionCode(Error::SANDBOX_ACCESS_ERROR);
            $sandbox = new PHPSandbox();
            $sandbox->execute(function(){
                return self::$sandboxes;
            });
        }

        /**
         * Whitelist mode plus a blacklist of exec functions must still block the registry.
         */
        public function testWhitelistModeRejectsRegistryDispatch(){
            $this->expectException(Error::class);
            $sandbox = new PHPSandbox();
            $sandbox->whitelistFunc('strlen');
            foreach(['system', 'exec', 'shell_exec', 'passthru', 'proc_open', 'popen'] as $func){
                $sandbox->blacklistFunc($func);
            }
            $sandbox->execute(function(){
                foreach(self::$sandboxes as $s){
                    $s->call_func('strlen', 'x');
                }
            });
        }

        /**
         * A single whitelisted array function must not reach the registry without a loop variable.
         */
        public function testWhitelistedArrayFuncCannotReachRegistry(){
            $this->expectException(Error::class);
            $this->expectExceptionCode(Error::SANDBOX_ACCESS_ERROR);
            $sandbox = new PHPSandbox();
            $sandbox->allow_variables = false;
            $sandbox->whitelistFunc('current');
            $sandbox->execute(<<<'CODE'
<?php
current(self::$sandboxes)->call_func("strlen", "x");
CODE
            );
        }

        /**
         * Turning class validation off must not re-open self/static/parent or the sandbox class.
         */
        public function testClassValidationDisabledStillRejectsScopeAndClassName(){
            $sandbox = new PHPSandbox();
            $sandbox->validate_classes = false;
            $sandbox->validate_types = false;
            $sandbox->allow_objects = true;
            $snippets = [
                '<?php return self::$sandboxes;',
                '<?php return \\PHPSandbox\\PHPSandbox::getSandbox("name");',
                '<?php return new \\PHPSandbox\\PHPSandbox;',
            ];
            foreach($snippets as $snippet){
                try {
                    $sandbox->execute($snippet);
                    $this->fail('Accepted sandbox access: ' . $snippet);
                } catch(Error $error){
                    $this->assertSame(Error::SANDBOX_ACCESS_ERROR, $error->getCode(), $snippet);
                }
            }
        }

        /**
         * Whitelisting the implementation class must not expose it inside user-defined types.
         */
        public function testSandboxClassCannotBeWhitelistedOrReferencedFromUserClass(){
            $sandbox = new PHPSandbox();
            $sandbox->allow_classes = true;
            $sandbox->allow_objects = true;
            $sandbox->whitelistClass('Box');
            $sandbox->whitelistClass('PHPSandbox\\PHPSandbox');
            $sandbox->whitelistType('PHPSandbox\\PHPSandbox');
            $snippets = [
                '<?php return new \\PHPSandbox\\PHPSandbox;',
                '<?php class Box { public static function sandbox(){ return \\PHPSandbox\\PHPSandbox::getSandbox("name"); } } return Box::sandbox();',
            ];
            foreach($snippets as $snippet){
                try {
                    $sandbox->execute($snippet);
                    $this->fail('Accepted sandbox class access: ' . $snippet);
                } catch(Error $error){
                    $this->assertSame(Error::SANDBOX_ACCESS_ERROR, $error->getCode(), $snippet);
                }
            }
        }

        /**
         * Dynamic method names must not allow indirect access to the dispatcher.
         */
        public function testDynamicMethodCallIsRejected(){
            $this->expectException(Error::class);
            $this->expectExceptionCode(Error::SANDBOX_ACCESS_ERROR);
            $sandbox = new PHPSandbox();
            $sandbox->execute(<<<'CODE'
<?php
$value = 'x';
$method = 'call_func';
$value->$method('strlen', 'x');
CODE
            );
        }

        /**
         * self:: inside a sandboxed class refers to that class, not the sandbox registry.
         */
        public function testSelfInsideSandboxedClassIsNotSandboxAccess(){
            $sandbox = new PHPSandbox();
            $sandbox->allow_classes = true;
            $sandbox->allow_constants = true;
            $result = $sandbox->execute(<<<'CODE'
<?php
class Box {
    const LABEL = "ok";
    public static function label(){
        return self::LABEL;
    }
}
return Box::label();
CODE
            );
            $this->assertSame('ok', $result);
        }
    }

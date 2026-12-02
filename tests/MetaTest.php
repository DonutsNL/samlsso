<?php
/**
 *  ------------------------------------------------------------------------
 *  samlSSO
 *
 *  samlSSO was inspired by the initial work of Derrick Smith's
 *  PhpSaml. This project's intend is to address some structural issues
 *  caused by the gradual development of GLPI and the broad amount of
 *  wishes expressed by the community.
 *
 *  Copyright (C) 2024 by Chris Gralike
 *  ------------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of samlSSO plugin for GLPI.
 *
 * samlSSO plugin is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * samlSSO is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with samlSSO. If not, see <http://www.gnu.org/licenses/> or
 * https://choosealicense.com/licenses/gpl-3.0/
 *
 * ------------------------------------------------------------------------
 *
 *  @package    samlSSO
 *  @version    1.4.0
 *  @author     Chris Gralike
 *  @copyright  Copyright (c) 2024 by Chris Gralike
 *  @license    GPLv3+
 *  @see        https://github.com/DonutsNL/samlSSO/readme.md
 *  @link       https://github.com/DonutsNL/samlSSO
 *  @since      1.0.0
 * ------------------------------------------------------------------------
 **/

declare(strict_types=1);

namespace OneLogin\Saml2 {
    /**
     * Stub Settings so metadata generation does not need a live certificate.
     */
    if (!class_exists('OneLogin\Saml2\Settings', false)) {
        class Settings {
            public static int $constructed = 0;
            public static ?\Throwable $mockThrow = null;
            public static string $metadata = '<?xml version="1.0"?><EntityDescriptor entityID="sp"></EntityDescriptor>';

            public function __construct(array $settings) {
                if (self::$mockThrow !== null) {
                    throw self::$mockThrow;
                }
                self::$constructed++;
            }

            public function getSPMetadata(): string {
                return self::$metadata;
            }
        }
    }
}

namespace Symfony\Component\HttpFoundation {
    if (!class_exists('Symfony\Component\HttpFoundation\Request', false)) {
        class Request {
            public function __construct(private array $query = []) {}

            public function get(string $key, mixed $default = null): mixed {
                return $this->query[$key] ?? $default;
            }
        }
    }

    if (!class_exists('Symfony\Component\HttpFoundation\Response', false)) {
        class Response {
            public function __construct(
                private string $content = '',
                private int $status = 200,
                private array $headers = []
            ) {}

            public function getStatusCode(): int {
                return $this->status;
            }

            public function getContent(): string {
                return $this->content;
            }
        }
    }
}

namespace {
    require_once __DIR__ . '/Shims.php';
    require_once __DIR__ . '/TestHarness.php';
    require_once __DIR__ . '/../src/LoginFlow/Meta.php';
}

namespace GlpiPlugin\Samlsso\Tests {
    use GlpiPlugin\Samlsso\Config\ConfigEntity;
    use GlpiPlugin\Samlsso\LoginFlow\Meta;
    use Symfony\Component\HttpFoundation\Request;
    use Symfony\Component\HttpFoundation\Response;

    /**
     * Public SP metadata endpoint, decoupled from debug (#205).
     */
    class MetaTest {
        private function reset(): void {
            ConfigEntity::$mockFields = [];
            ConfigEntity::$mockThrow = null;
            ConfigEntity::$mockIsValid = true;
            ConfigEntity::$mockIsActive = true;
            ConfigEntity::$mockIsDeleted = false;
            ConfigEntity::$mockConstructed = 0;
            \OneLogin\Saml2\Settings::$constructed = 0;
            \OneLogin\Saml2\Settings::$mockThrow = null;
            \OneLogin\Saml2\Settings::$metadata = '<?xml version="1.0"?><EntityDescriptor entityID="sp"></EntityDescriptor>';
            if (property_exists(\Toolbox::class, 'metaLog')) {
                \Toolbox::$metaLog = [];
            }
        }

        public function testExposedWithoutDebug(): void {
            $this->reset();
            ConfigEntity::$mockFields = [
                ConfigEntity::EXPOSE_SP_METADATA => true,
                ConfigEntity::DEBUG => 0,
                ConfigEntity::IS_ACTIVE => 1,
            ];
            $response = (new Meta())->getSPMeta(new Request(['idpId' => 7]));
            if ($response->getStatusCode() !== 200 || !str_contains((string) $response->getContent(), 'EntityDescriptor')) {
                throw new \Exception('Expected SP metadata XML when exposure is on and debug is off.');
            }
            if (\OneLogin\Saml2\Settings::$constructed !== 1) {
                throw new \Exception('Settings must be built from getPhpSamlConfig when exposure is on.');
            }
            echo "✅ Meta: exposure on, debug off returns metadata (#205)\n";
        }

        public function testHiddenWhenExposureOffEvenIfDebugOn(): void {
            $this->reset();
            ConfigEntity::$mockFields = [
                ConfigEntity::EXPOSE_SP_METADATA => 0,
                ConfigEntity::DEBUG => 1,
                ConfigEntity::IS_ACTIVE => 1,
            ];
            $response = (new Meta())->getSPMeta(new Request(['idpId' => 7]));
            $this->assertHidden($response, 'debug on must not expose metadata');
            if (\OneLogin\Saml2\Settings::$constructed !== 0) {
                throw new \Exception('Settings must not be built when exposure is off.');
            }
            self::assertLogged('metadata hidden for id 7');
            echo "✅ Meta: exposure off, debug on returns 404 (#205)\n";
        }

        public function testInvalidId(): void {
            $this->reset();
            ConfigEntity::$mockThrow = new \RuntimeException('must not load');
            $response = (new Meta())->getSPMeta(new Request(['idpId' => 'nope']));
            $this->assertHidden($response, 'invalid id');
            if (ConfigEntity::$mockConstructed !== 0) {
                throw new \Exception('Invalid id must not load a configuration.');
            }
            echo "✅ Meta: invalid id returns 404 (#205)\n";
        }

        public function testInactiveAndFailure(): void {
            $this->reset();
            ConfigEntity::$mockIsActive = false;
            ConfigEntity::$mockFields = [ConfigEntity::EXPOSE_SP_METADATA => true];
            $response = (new Meta())->getSPMeta(new Request(['idpId' => 7]));
            $this->assertHidden($response, 'inactive idp');

            $this->reset();
            ConfigEntity::$mockFields = [
                ConfigEntity::EXPOSE_SP_METADATA => true,
                ConfigEntity::IS_ACTIVE => 1,
            ];
            \OneLogin\Saml2\Settings::$mockThrow = new \Exception('sign failed');
            $response = (new Meta())->getSPMeta(new Request(['idpId' => 7]));
            $this->assertHidden($response, 'generation failure');
            self::assertLogged('sign failed');
            echo "✅ Meta: inactive IdP and generation failure return 404 (#205)\n";
        }

        public function testNonTrueExposureStaysHidden(): void {
            $this->reset();
            ConfigEntity::$mockFields = [
                ConfigEntity::EXPOSE_SP_METADATA => 'no',
                ConfigEntity::IS_ACTIVE => 1,
            ];
            $response = (new Meta())->getSPMeta(new Request(['idpId' => 7]));
            $this->assertHidden($response, 'string no must not expose metadata');
            if (\OneLogin\Saml2\Settings::$constructed !== 0) {
                throw new \Exception('Settings must not be built unless exposure is boolean true.');
            }
            echo "✅ Meta: non-true exposure value returns 404 (#205)\n";
        }

        public function testInvalidXmlIsRefused(): void {
            $this->reset();
            ConfigEntity::$mockFields = [
                ConfigEntity::EXPOSE_SP_METADATA => true,
                ConfigEntity::IS_ACTIVE => 1,
            ];
            \OneLogin\Saml2\Settings::$metadata = 'not xml';
            $response = (new Meta())->getSPMeta(new Request(['idpId' => 7]));
            $this->assertHidden($response, 'invalid xml');
            self::assertLogged('metadata is not valid XML for id 7');
            echo "✅ Meta: invalid metadata XML returns 404 (#205)\n";
        }

        public function testInvalidConfigurationLog(): void {
            $this->reset();
            ConfigEntity::$mockIsValid = false;
            ConfigEntity::$mockFields = [ConfigEntity::EXPOSE_SP_METADATA => true];
            $response = (new Meta())->getSPMeta(new Request(['idpId' => 7]));
            $this->assertHidden($response, 'invalid configuration');
            self::assertLogged('invalid configuration for id 7');
            echo "✅ Meta: invalid configuration is logged as such (#205)\n";
        }

        private static function assertLogged(string $needle): void
        {
            if (!property_exists(\Toolbox::class, 'metaLog')) {
                return;
            }
            $logged = implode("\n", \Toolbox::$metaLog);
            if (!str_contains($logged, $needle)) {
                throw new \Exception("Expected server log to contain '$needle'. Got: $logged");
            }
        }

        private function assertHidden(Response $response, string $why): void {
            $body = (string) $response->getContent();
            if ($response->getStatusCode() !== 404 || str_contains($body, '7') || !str_contains($body, 'Not found.')) {
                throw new \Exception("Expected generic 404 ($why), got {$response->getStatusCode()} $body");
            }
        }
    }
}

namespace {
    $test = new GlpiPlugin\Samlsso\Tests\MetaTest();
    try {
        $test->testExposedWithoutDebug();
        $test->testHiddenWhenExposureOffEvenIfDebugOn();
        $test->testInvalidId();
        $test->testInactiveAndFailure();
        $test->testNonTrueExposureStaysHidden();
        $test->testInvalidXmlIsRefused();
        $test->testInvalidConfigurationLog();
    } catch (\Exception $e) {
        echo "\n❌ Test Failed: " . $e->getMessage() . "\n";
        exit(1);
    }
}

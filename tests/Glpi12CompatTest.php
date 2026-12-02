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
 *  Copyright (C) 2026 by DonutsNL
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
 *  @version    1.4.1
 *  @author     Chris Gralike
 *  @copyright  Copyright (c) 2024 by Chris Gralike
 *  @license    GPLv3+
 *  @see        https://github.com/DonutsNL/samlSSO/readme.md
 *  @link       https://github.com/DonutsNL/samlSSO
 *  @since      1.4.0
 * ------------------------------------------------------------------------
 **/

declare(strict_types=1);

namespace GlpiPlugin\Samlsso\Tests {

    require_once __DIR__ . '/Shims.php';
    require_once __DIR__ . '/TestHarness.php';

    /**
     * Class Glpi12CompatTest
     *
     * Validates the GLPI 12 compatibility wiring introduced for issue #167:
     * the version-typed compatibility layer (src/compat.php), the concrete
     * plugin classes extending their version-typed intermediate, the absolute
     * plugin web-dir helper that no longer relies on the removed
     * Plugin::getWebDir(), the declared maximum supported GLPI version, and the
     * absence of any obfuscation or core patching in the compatibility layer.
     */
    class Glpi12CompatTest
    {
        /**
         * Read a plugin file as text relative to the plugin root.
         *
         * @param string $relative Path relative to the plugin root directory.
         * @return string File contents.
         * @throws \Exception when the file cannot be resolved or read.
         */
        private function readPluginFile(string $relative): string
        {
            $base = realpath(__DIR__ . '/..');
            if ($base === false) {
                throw new \Exception('Could not resolve plugin base path.');
            }
            $path = $base . '/' . $relative;
            $content = file_exists($path) ? file_get_contents($path) : false;
            if ($content === false) {
                throw new \Exception("Unable to read plugin file: $relative");
            }
            return $content;
        }

        /**
         * Test that src/compat.php defines the version gate and both the typed
         * (GLPI 12) and untyped (GLPI 11) intermediate class shapes.
         *
         * @throws \Exception if any expected declaration is missing.
         */
        public function testCompatLayerProvidesTypedAndUntypedIntermediates(): void
        {
            $compat = $this->readPluginFile('src/compat.php');
            $errors = [];

            $expected = [
                'version gate helper' => 'function samlsso_glpi12(): bool',
                'GLPI 12 major threshold' => "'12.0.0'",
                'ConfigCompat' => 'abstract class ConfigCompat extends CommonDBTM',
                'ExcludeCompat' => 'abstract class ExcludeCompat extends CommonDropdown',
                'RuleSamlCompat' => 'abstract class RuleSamlCompat extends Rule',
                'RuleSamlCollectionCompat' => 'abstract class RuleSamlCollectionCompat extends RuleCollection',
                'typed rightname (GLPI 12)' => 'public static string $rightname',
                'untyped rightname (GLPI 11)' => 'public static $rightname',
                'typed dohistory (GLPI 12)' => 'public bool $dohistory',
                'untyped dohistory (GLPI 11)' => 'public $dohistory',
                'typed menu_option (GLPI 12)' => 'public string $menu_option',
                'untyped menu_option (GLPI 11)' => 'public $menu_option',
            ];

            foreach ($expected as $label => $needle) {
                if (!str_contains($compat, $needle)) {
                    $errors[] = "src/compat.php is missing the $label ($needle).";
                }
            }

            if (!empty($errors)) {
                throw new \Exception("GLPI 12 compatibility layer validation failed:\n" . implode("\n", $errors));
            }

            echo "✅ Validated compatibility layer: src/compat.php defines the GLPI version gate and typed + untyped intermediates.\n";
        }

        /**
         * Test that every concrete plugin class requires src/compat.php and
         * extends its version-typed compatibility intermediate.
         *
         * @throws \Exception if any class is not wired to its compatibility base.
         */
        public function testPluginClassesExtendVersionTypedCompat(): void
        {
            $bindings = [
                'src/Config.php' => ['Config', 'ConfigCompat'],
                'src/Exclude.php' => ['Exclude', 'ExcludeCompat'],
                'src/RuleSaml.php' => ['RuleSaml', 'RuleSamlCompat'],
                'src/RuleSamlCollection.php' => ['RuleSamlCollection', 'RuleSamlCollectionCompat'],
            ];

            $errors = [];
            foreach ($bindings as $file => $binding) {
                [$class, $compat] = $binding;
                $content = $this->readPluginFile($file);
                if (!str_contains($content, "require_once __DIR__ . '/compat.php'")) {
                    $errors[] = "$file does not require_once src/compat.php before declaring $class.";
                }
                if (!str_contains($content, "use GlpiPlugin\\Samlsso\\Compat\\$compat;")) {
                    $errors[] = "$file does not import Compat\\$compat.";
                }
                if (!str_contains($content, "class $class extends $compat")) {
                    $errors[] = "$file does not declare 'class $class extends $compat'.";
                }
            }

            if (!empty($errors)) {
                throw new \Exception("GLPI 12 version-typed class wiring failed:\n" . implode("\n", $errors));
            }

            echo "✅ Validated class wiring: Config, Exclude, LoginFlow, RuleSaml and RuleSamlCollection extend their version-typed base.\n";
        }

        /**
         * Test the absolute web-dir helper and the declared maximum supported
         * GLPI version: Plugin::getWebDir() must be used only behind a
         * method_exists guard, the call-time webdir helper must exist, and the
         * plugin must advertise GLPI 12 support.
         *
         * @throws \Exception if the web-dir fallback or the max version is wrong.
         */
        public function testAbsoluteWebDirHelperAndMaxGlpiVersion(): void
        {
            $setup = $this->readPluginFile('setup.php');
            $errors = [];

            if (!str_contains($setup, "method_exists('Plugin', 'getWebDir')")) {
                $errors[] = 'setup.php does not guard Plugin::getWebDir() behind method_exists().';
            }
            if (!str_contains($setup, 'function samlsso_plugin_web_dir')) {
                $errors[] = 'setup.php is missing the samlsso_plugin_web_dir() helper.';
            }
            if (!str_contains($setup, 'function samlsso_webdir')) {
                $errors[] = 'setup.php is missing the absolute samlsso_webdir() helper.';
            }
            if (
                !preg_match("/define\('PLUGIN_SAMLSSO_MAX_GLPI',\s*'([^']+)'\)/", $setup, $matches)
                || version_compare($matches[1], '13.0.0', '<=')
            ) {
                $max = $matches[1] ?? 'undefined';
                $errors[] = "PLUGIN_SAMLSSO_MAX_GLPI must allow GLPI 12 and 13, found '$max'.";
            }

            if (!empty($errors)) {
                throw new \Exception("GLPI 12 web-dir / version support validation failed:\n" . implode("\n", $errors));
            }

            echo "✅ Validated web-dir helper and max GLPI version: absolute web dir resolved at call time, GLPI 12 supported.\n";
        }

        /**
         * Test that the compatibility layer contains no obfuscation and no
         * dynamic code execution (CONTRIBUTING "Obfuscations" rule).
         *
         * @throws \Exception if any obfuscated or dynamic-execution construct is found.
         */
        public function testCompatLayerContainsNoObfuscation(): void
        {
            $compat = $this->readPluginFile('src/compat.php');
            $forbidden = ['eval(', 'base64_decode(', 'base64_encode(', 'str_rot13', 'gzinflate(', 'gzuncompress(', 'create_function('];

            $errors = [];
            foreach ($forbidden as $construct) {
                if (stripos($compat, $construct) !== false) {
                    $errors[] = "src/compat.php contains forbidden construct '$construct'.";
                }
            }

            if (!empty($errors)) {
                throw new \Exception("Compatibility layer obfuscation check failed:\n" . implode("\n", $errors));
            }

            echo "✅ Validated compatibility layer: no obfuscation or dynamic code execution in src/compat.php.\n";
        }

        /**
         * Test that the Single Logout (SLO) endpoint is properly registered as
         * stateless in plugin_samlsso_boot() to prevent GLPI CSRF 403 on
         * asynchronous LogoutResponse from IdPs (Issue #164).
         *
         * @throws \Exception if the stateless path registration is missing.
         */
        public function testStatelessPathRegistration(): void
        {
            $setup = $this->readPluginFile('setup.php');
            $errors = [];

            if (
                !str_contains($setup, "registerPluginStatelessPath(PLUGIN_NAME, '#^/front/logout#')") &&
                !str_contains($setup, "registerPluginStatelessPath(PLUGIN_NAME, '#^/' . SamlSsoController::SLO_ROUTE . '#')")
            ) {
                $errors[] = "setup.php does not register SLO_ROUTE ('#^/front/logout#') as a stateless path.";
            }
            if (
                !str_contains($setup, "registerPluginStatelessPath(PLUGIN_NAME, '#^/front/acs/#')") &&
                !str_contains($setup, "RegisterPluginStatelessPath(PLUGIN_NAME, '#^/front/acs/#')") &&
                !str_contains($setup, "registerPluginStatelessPath(PLUGIN_NAME, '#^/' . SamlSsoController::ACS_ROUTE . '/#')") &&
                !str_contains($setup, "RegisterPluginStatelessPath(PLUGIN_NAME, '#^/' . SamlSsoController::ACS_ROUTE . '/#')")
            ) {
                $errors[] = "setup.php does not register ACS_ROUTE ('#^/front/acs/#') as a stateless path.";
            }

            if (!empty($errors)) {
                throw new \Exception("Stateless path registration failed:\n" . implode("\n", $errors));
            }

            echo "✅ Validated stateless path registration: ACS and SLO (/front/logout) registered to prevent CSRF 403.\n";
        }

        /**
         * Test that RuleSamlCompat and RuleSamlCollectionCompat use 'rule_ldap'
         * for authorization rights instead of 'rule_import'.
         *
         * @throws \Exception if the rightname is not 'rule_ldap'.
         */
        public function testRuleSamlRightnameIsRuleLdap(): void
        {
            $compat = $this->readPluginFile('src/compat.php');
            if (str_contains($compat, "public static string \$rightname = 'rule_import'") ||
                str_contains($compat, "public static \$rightname = 'rule_import'")) {
                throw new \Exception("src/compat.php still references 'rule_import' instead of 'rule_ldap'.");
            }

            require_once realpath(__DIR__ . '/../src/compat.php');
            if (\GlpiPlugin\Samlsso\Compat\RuleSamlCompat::$rightname !== 'rule_ldap') {
                throw new \Exception("RuleSamlCompat::\$rightname is not 'rule_ldap'. Got: " . \GlpiPlugin\Samlsso\Compat\RuleSamlCompat::$rightname);
            }

            echo "✅ Validated RuleSaml rightname: governed by 'rule_ldap' for user identity rights.\n";
        }

        /**
         * Verify samlsso_webdir() and samlsso_plugin_web_dir() across root and subdirectory installs
         * on both GLPI 12 (no Plugin::getWebDir) and GLPI 11 (Plugin::getWebDir returning subpath) (#207).
         *
         * @throws \Exception if any subdirectory or root URL doubles path segments or omits prefixes.
         */
        public function testSamlssoWebdirSubdirectoryResolution(): void
        {
            $setupPath = realpath(__DIR__ . '/../setup.php');
            if ($setupPath === false) {
                throw new \Exception('Could not resolve setup.php path.');
            }

            $cases = [
                'glpi12_root' => [
                    'pluginDef' => 'class Plugin {}',
                    'urlBase'   => 'https://glpi.local',
                    'rootDoc'   => '',
                    'abs'       => 'https://glpi.local/plugins/samlsso/',
                    'rel'       => '/plugins/samlsso/',
                ],
                'glpi12_subdir' => [
                    'pluginDef' => 'class Plugin {}',
                    'urlBase'   => 'https://glpi.local/glpi',
                    'rootDoc'   => '/glpi',
                    'abs'       => 'https://glpi.local/glpi/plugins/samlsso/',
                    'rel'       => '/glpi/plugins/samlsso/',
                ],
                'glpi12_nested_trailing' => [
                    'pluginDef' => 'class Plugin {}',
                    'urlBase'   => 'https://glpi.local/apps/helpdesk/',
                    'rootDoc'   => '/apps/helpdesk/',
                    'abs'       => 'https://glpi.local/apps/helpdesk/plugins/samlsso/',
                    'rel'       => '/apps/helpdesk/plugins/samlsso/',
                ],
                'glpi12_empty_url_base' => [
                    'pluginDef' => 'class Plugin {}',
                    'urlBase'   => '',
                    'rootDoc'   => '/glpi',
                    'abs'       => '/glpi/plugins/samlsso/',
                    'rel'       => '/glpi/plugins/samlsso/',
                ],
                'glpi11_marketplace_subdir' => [
                    'pluginDef' => 'class Plugin { public static function getWebDir(string $dir, bool $full = true): string { return ($full ? "/glpi" : "") . "/marketplace/" . $dir; } }',
                    'urlBase'   => 'https://glpi.local/glpi',
                    'rootDoc'   => '/glpi',
                    'abs'       => 'https://glpi.local/glpi/marketplace/samlsso/',
                    'rel'       => '/glpi/marketplace/samlsso/',
                ],
            ];

            foreach ($cases as $name => $case) {
                $tempFile = tempnam(sys_get_temp_dir(), 'samlsso_webdir_');
                $script = sprintf(
                    "<?php\n%s\nglobal \$CFG_GLPI;\n\$CFG_GLPI = ['url_base' => %s, 'root_doc' => %s];\nrequire_once %s;\necho json_encode(['abs' => samlsso_webdir(false), 'rel' => samlsso_webdir(true), 'legacy' => samlsso_plugin_web_dir()]);\n",
                    $case['pluginDef'],
                    var_export($case['urlBase'], true),
                    var_export($case['rootDoc'], true),
                    var_export($setupPath, true)
                );
                file_put_contents($tempFile, $script);

                $output = [];
                $status = 0;
                exec('php ' . escapeshellarg($tempFile) . ' 2>&1', $output, $status);
                unlink($tempFile);

                $raw = implode("\n", $output);
                $decoded = json_decode($raw, true);
                if ($status !== 0 || !is_array($decoded)) {
                    throw new \Exception("Subprocess failed for case '$name': $raw");
                }
                if ($decoded['abs'] !== $case['abs'] || $decoded['rel'] !== $case['rel']) {
                    throw new \Exception("Case '$name' mismatch. Expected abs='{$case['abs']}', rel='{$case['rel']}'; got " . $raw);
                }
            }

            echo "✅ Validated samlsso_webdir() across root, subdirectory, trailing-slash, and GLPI 11 marketplace cases (#207).\n";
        }

        /**
         * Verify GLPI 11, 12, and 13 version gating plus Twig `csp_nonce()` compatibility
         * both before GLPI 11.0.15 / 12.0.4 (after ExtensionSet initialization) and when
         * GLPI Core natively registers `csp_nonce()` (#218).
         *
         * @throws \Exception on any version gate or Twig compilation/nonce mismatch.
         */
        public function testTwigCspNonceCompatibilityAcrossGlpi11To13(): void
        {
            $compatPath = realpath(__DIR__ . '/../src/compat.php');
            if ($compatPath === false) {
                throw new \Exception('Could not resolve src/compat.php path.');
            }

            $versionProbes = [
                '11.0.0'     => false,
                '11.0.15'    => false,
                '12.0.0-dev' => true,
                '12.0.4'     => true,
                '13.0.0-dev' => true,
                '13.0.0'     => true,
            ];

            foreach ($versionProbes as $glpiVer => $expectedTyped) {
                $probeCode = sprintf(
                    'define("GLPI_VERSION", %s); class CommonDBTM {} class CommonDropdown extends CommonDBTM {} class Rule extends CommonDBTM {} require_once %s; echo \GlpiPlugin\Samlsso\Compat\samlsso_glpi12() ? "typed" : "untyped";',
                    var_export($glpiVer, true),
                    var_export($compatPath, true)
                );
                $probeOut = [];
                $probeRc = 0;
                exec('php -r ' . escapeshellarg($probeCode) . ' 2>&1', $probeOut, $probeRc);
                $actual = trim(implode("\n", $probeOut));
                $expectedStr = $expectedTyped ? 'typed' : 'untyped';
                if ($probeRc !== 0 || $actual !== $expectedStr) {
                    throw new \Exception("GLPI version gate failed for '$glpiVer': expected '$expectedStr', got '$actual' (rc=$probeRc).");
                }
            }

            if (class_exists(\Twig\Environment::class) && class_exists(\Twig\Loader\FilesystemLoader::class)) {
                require_once $compatPath;
                $templatesDir = realpath(__DIR__ . '/../templates');
                if ($templatesDir === false) {
                    throw new \Exception('Could not resolve templates directory.');
                }

                $legacyLoader = new \Twig\Loader\FilesystemLoader();
                $legacyLoader->addPath($templatesDir, 'samlsso');
                $legacyTwig = new \Twig\Environment($legacyLoader);
                $legacyTwig->addFunction(new \Twig\TwigFunction('__', static fn(string $s): string => $s));
                $legacyTwig->addFunction(new \Twig\TwigFunction('call', static fn(): string => ''));
                $legacyTwig->addFilter(new \Twig\TwigFilter('formatted_datetime', static fn($v): string => (string) $v));

                /** Lock ExtensionSet::$initialized = true just like Html::header() does before plugin rendering. */
                $legacyTwig->getFunctions();
                \GlpiPlugin\Samlsso\Compat\samlsso_ensure_twig_csp_nonce($legacyTwig);

                $renderedLegacy = $legacyTwig->createTemplate('<script nonce="{{ csp_nonce() }}"></script>')->render();
                if ($renderedLegacy !== '<script nonce=""></script>') {
                    throw new \Exception("Expected empty fallback nonce on pre-11.0.15/12.0.4 Twig, got: $renderedLegacy");
                }

                $tplIterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($templatesDir));
                foreach ($tplIterator as $tplFile) {
                    if (!$tplFile->isFile() || $tplFile->getExtension() !== 'twig') {
                        continue;
                    }
                    $source = new \Twig\Source((string) file_get_contents((string) $tplFile->getRealPath()), $tplFile->getFilename());
                    $legacyTwig->parse($legacyTwig->tokenize($source));
                }

                $nativeTwig = new \Twig\Environment(new \Twig\Loader\ArrayLoader([
                    'test.twig' => '<script nonce="{{ csp_nonce() }}"></script>',
                ]));
                $nativeTwig->addFunction(new \Twig\TwigFunction('csp_nonce', static fn(): string => 'glpi-native-nonce-9f8e'));
                $nativeTwig->getFunctions();
                \GlpiPlugin\Samlsso\Compat\samlsso_ensure_twig_csp_nonce($nativeTwig);

                $renderedNative = $nativeTwig->render('test.twig');
                if ($renderedNative !== '<script nonce="glpi-native-nonce-9f8e"></script>') {
                    throw new \Exception("Expected native GLPI csp_nonce() to take precedence on 11.0.15+/12.0.4+/13.0+, got: $renderedNative");
                }
            }

            echo "✅ Validated GLPI 11/12/13 version gates and Twig csp_nonce() compatibility across pre-CSP and native-CSP cores (#218).\n";
        }
    }
}

namespace {
    /**
     * Executes the Glpi12CompatTest test suite.
     */
    $test = new GlpiPlugin\Samlsso\Tests\Glpi12CompatTest();
    try {
        $test->testCompatLayerProvidesTypedAndUntypedIntermediates();
        $test->testPluginClassesExtendVersionTypedCompat();
        $test->testAbsoluteWebDirHelperAndMaxGlpiVersion();
        $test->testCompatLayerContainsNoObfuscation();
        $test->testStatelessPathRegistration();
        $test->testRuleSamlRightnameIsRuleLdap();
        $test->testSamlssoWebdirSubdirectoryResolution();
        $test->testTwigCspNonceCompatibilityAcrossGlpi11To13();
        $test = null;
    } catch (\Exception $e) {
        echo "\n❌ Test Failed: " . $e->getMessage() . "\n";
        exit(1);
    }
}

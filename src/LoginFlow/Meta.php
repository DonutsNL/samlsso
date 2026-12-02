<?php
declare(strict_types=1);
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

namespace GlpiPlugin\Samlsso\LoginFlow;

use Exception;
use OneLogin\Saml2\Settings;                                                        // Required to generate XML metadata
use GlpiPlugin\Samlsso\Config\ConfigEntity;                                         // Required to fetch requested SAML configuration
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Toolbox;

/**
 *  Responsible to handle any requests for Metadata.
 *  invoked by the MetaController.
 */
class Meta
{
    public const STAG  = '<xml><error>';
    public const ETAG  = '</error></xml>';

    /**
     * Returns SP EntityDescriptor XML for an active, exposed IdP or a generic 404.
     *
     * @param Request $request HTTP request; route parameter idpId selects the IdP.
     * @return Response SP metadata (200) or generic XML error (404).
     */
    final public function getSPMeta(Request $request): Response
    {
        $idpId = filter_var($request->get('idpId'), FILTER_VALIDATE_INT);
        if ($idpId === false || $idpId < 1) {
            self::logRefusal('invalid id');
            return self::notFound();
        }

        try {
            $configEntity = new ConfigEntity($idpId);
            if (!$configEntity->isValid()) {
                self::logRefusal('invalid configuration for id ' . $idpId);
                return self::notFound();
            }
            if (!$configEntity->isActive() || $configEntity->isDeleted()) {
                self::logRefusal('inactive or deleted id ' . $idpId);
                return self::notFound();
            }
            if ($configEntity->getField(ConfigEntity::EXPOSE_SP_METADATA) !== true) {
                self::logRefusal('metadata hidden for id ' . $idpId);
                return self::notFound();
            }

            $samlSettings = new Settings($configEntity->getPhpSamlConfig());
            $metadata = self::metadataDocument($samlSettings->getSPMetadata());
            if ($metadata === null) {
                self::logRefusal('metadata is not valid XML for id ' . $idpId);
                return self::notFound();
            }

            return new Response($metadata, 200, ['Content-Type' => 'text/xml']);
        } catch (Exception $e) {
            self::logRefusal('metadata generation failed for id ' . $idpId . ': ' . $e->getMessage());
            return self::notFound();
        }
    }

    /**
     * Accepts only a string that DOM can load as XML.
     *
     * A Stringable object is cast once. Any other type, an empty string, or a
     * document DOM rejects is refused.
     *
     * @param mixed $metadata Value returned by Settings::getSPMetadata().
     * @return string|null XML document, or null when it must not be served.
     */
    private static function metadataDocument(mixed $metadata): ?string
    {
        if (is_object($metadata) && method_exists($metadata, '__toString')) {
            $metadata = (string) $metadata;
        }
        if (!is_string($metadata) || $metadata === '') {
            return null;
        }

        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($metadata);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($loaded !== true) {
            return null;
        }

        return $metadata;
    }

    /**
     * Writes a refusal reason to the plugin error log; HTTP responses stay generic.
     *
     * @param string $reason Operator-facing detail for files/_log (not exposed in XML).
     * @return void
     */
    private static function logRefusal(string $reason): void
    {
        Toolbox::logInFile(PLUGIN_NAME . '-errors', 'SP metadata refused: ' . $reason . "\n", true);
    }

    /**
     * Builds the generic metadata refusal response shared by all failure paths.
     *
     * @return Response HTTP 404 with pseudo-XML body and text/xml content type.
     */
    private static function notFound(): Response
    {
        return new Response(
            self::STAG . __('Not found.', PLUGIN_NAME) . self::ETAG,
            404,
            ['Content-Type' => 'text/xml']
        );
    }
}

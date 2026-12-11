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
 *  @version    1.4.1
 *  @author     Chris Gralike
 *  @copyright  Copyright (c) 2024 by Chris Gralike
 *  @license    GPLv3+
 *  @see        https://github.com/DonutsNL/samlSSO/readme.md
 *  @link       https://github.com/DonutsNL/samlSSO
 *  @since      1.0.0
 * ------------------------------------------------------------------------
 **/

namespace GlpiPlugin\Samlsso\LoginFlow;

use Throwable;
use OneLogin\Saml2\Utils;
use OneLogin\Saml2\Settings;
use OneLogin\Saml2\Response;
use GlpiPlugin\Samlsso\LoginFlow;
use GlpiPlugin\Samlsso\LoginState;
use GlpiPlugin\Samlsso\Config\ConfigEntity;
use Symfony\Component\HttpFoundation\Request;

/**
 * Responsible to handle the incoming samlResponse. This object should
 * validate we are actually expecting an response and if we do validate it
 * If the response is valid, perform a callback to the loginFlow to handle
 * authentication, user creation and what not. Class is called by /front/acs.php
 *
 * This class is intended to be very unforgivable given its the vulnerable nature
 * of the samlResponse assertion while providing enough logging for the administrator
 * to figure out whats going on and how to resolve or prevent issues.
 *
 * Invoked by the AcsController
 */
class Acs extends LoginFlow
{

    // Define some error headers we use allot, not the best place but ok for now.
    public const EXTENDED_HEADER = "================ BEGIN EXTENDED =================\n\n";
    public const EXTENDED_FOOTER = "================= END EXTENDED ==================\n\n";
    public const SERVER_OBJ      = "###############  ServerGlobal  ##################\n\n";
    public const STATE_OBJ       = "###############    StateObj    ##################\n\n";
    public const RESPONSE_OBJ    = "###############    Response    ##################\n\n";
    public const ERRORS          = "###############     Errors     ##################\n\n";

    /**
     * Stores the loginState object.
     * @since 1.0.0
     */
    protected ?LoginState $state = null;

    /**
     * Stores the debug param.
     * @since 1.0.0
     * @var bool
     */
    private $debug          = null;

    /**
     * Stores the idpId.
     * @since 1.2.0
     * @var int
     */
    private $idpId          = null;

    /**
     * Stores the samlResponse.
     * @since 1.2.0
     * @var Response
     */
    private $samlResponse   = null;

    /**
     * Stores the idp configuration.
     * @since 1.2.0
     * @var ConfigEntity
     */
    protected $configEntity = null;


    /**
     * Init pre fetches loginState or fails.
     *
     * @param Request $request Incoming HTTP request
     * @return void
     * @since 1.0.0
     */
    public function init(Request $request)             #NOSONAR Yes TLDR not fixing it.
    {
        if (!$request->isMethod('POST')) {
            $this->printError(
                sprintf(__('The received idp response did not contain the required samlResponse POST body or idpId to authenticate the user, see: %s for more information', PLUGIN_NAME), 'https://codeberg.org/QuinQuies/glpisaml/wiki/ACS.php'),
                __('Samlsso->acs->init->NoSamlResponse', PLUGIN_NAME),
                Acs::EXTENDED_HEADER .
                    Acs::SERVER_OBJ . $this->getSafeServerContext() . "\n\n" .
                    Acs::EXTENDED_FOOTER . "\n"
            );
            return;
        }

        $samlResponse = $request->request->get('SAMLResponse');         // Get post fields only
        $rawIdpId = $request->get(LoginState::IDP_ID);
        $this->idpId = ($rawIdpId !== null && $rawIdpId !== '' && is_numeric($rawIdpId)) ? (int) $rawIdpId : -1;

        if (!empty($samlResponse) && $this->idpId > 0) {
            try {
                $this->configEntity = new ConfigEntity($this->idpId);
            } catch (Throwable $e) {
                $this->printError(
                    sprintf(__("Unable to fetch idp configuration with id: %s from database", PLUGIN_NAME), $this->idpId),
                    __('Samlsso->acs->init->FetchConfig', PLUGIN_NAME)
                );
            }

            $entityId = $this->configEntity->getField(ConfigEntity::ID);
            if (
                !$this->configEntity->isValid() ||
                !$this->configEntity->isActive() ||
                $this->configEntity->isDeleted() ||
                (int)$entityId !== (int)$this->idpId
            ) {
                $this->printError(
                    sprintf(__('The requested IdP configuration with id %s is inactive, deleted, or invalid.', PLUGIN_NAME), (string)$this->idpId),
                    __('Samlsso->acs->init->InactiveOrDeletedIdp', PLUGIN_NAME)
                );
            }

            $this->debug = ($this->configEntity->getField(ConfigEntity::DEBUG)) ? true : false;

            $this->configureProxyVars();
            
            /**
             * Detect LogoutResponse (SLO return from IDP) and redirect silently.
             * Without this, the LogoutResponse is incorrectly processed as an AuthnResponse
             * causing Utils::getStatus() to throw "Missing Status on response".
             *
             * @see https://github.com/DonutsNL/samlsso/issues/138
             */
            $decoded = base64_decode($samlResponse);
            if (is_string($decoded) && preg_match('/^\s*<(?:[a-zA-Z0-9_-]+:)?LogoutResponse\b/', $decoded) === 1) {
                \Html::redirect(samlsso_webdir() . \GlpiPlugin\Samlsso\Controller\SamlSsoController::SLO_ROUTE);
            }
            
            $this->setupSamlResponse($samlResponse);
            $this->fetchRequestState($request);

            if ((int)$this->state->getIdpId() !== (int)$this->idpId) {
                $this->printError(
                    sprintf(
                        __('The IdP ID in the session state (%d) does not match the ACS route IdP ID (%d).', PLUGIN_NAME),
                        (int)$this->state->getIdpId(),
                        (int)$this->idpId
                    ),
                    __('Samlsso->acs->init->IdpMismatch', PLUGIN_NAME)
                );
            }

            $this->assertSaml();
        } else {
            $this->printError(
                sprintf(__('The received idp response did not contain the required samlResponse POST body or idpId to authenticate the user, see: %s for more information', PLUGIN_NAME), 'https://codeberg.org/QuinQuies/glpisaml/wiki/ACS.php'),
                __('Samlsso->acs->init->NoSamlResponse', PLUGIN_NAME),
                Acs::EXTENDED_HEADER .
                    Acs::SERVER_OBJ . $this->getSafeServerContext() . "\n\n" .
                    Acs::EXTENDED_FOOTER . "\n"
            );
        }
    }

    /**
     * Configure proxy variables for Utils if configured.
     *
     * @return void
     */
    private function configureProxyVars(): void
    {
        if ($this->configEntity->getField(ConfigEntity::PROXIED)) {
            try {
                $samltoolkit = new Utils();
                $samltoolkit::setProxyVars(true);
            } catch (Throwable $e) {
                $this->printError(
                    $e->getMessage(),
                    __('Samlsso->acs->init->phpsaml->Utils->setProxyVars', PLUGIN_NAME)
                );
            }
        }
    }

    /**
     * Set up the SAML response settings and response object.
     *
     * @param string $samlResponse The raw SAML Response string
     * @return void
     */
    private function setupSamlResponse(string $samlResponse): void
    {
        $samlSettings = null;
        try {
            $phpSamlConfig = $this->configEntity->getPhpSamlConfig();
            $samlSettings = new Settings($phpSamlConfig);
        } catch (Throwable $e) {
            $this->printError(
                __('PHP-SAML could not initialize the settings object using the configEntity.', PLUGIN_NAME) . $e->getMessage(),
                __('Samlsso->acs->init->phpsaml->initializeSettings', PLUGIN_NAME)
            );
        }

        try {
            $this->samlResponse = new Response($samlSettings, $samlResponse);
        } catch (Throwable $e) {
            $this->printError(
                __('PHP-SAML library could not process samlResponse and reported the error:', PLUGIN_NAME) . $e->getMessage(),
                __('Samlsso->acs->init->phpsaml->initializeResponse', PLUGIN_NAME)
            );
        }
    }

    /**
     * Fetch the login request state from the database.
     * If the response is unsolicited or lacks a state-machine-registered request ID,
     * verify that the incoming ACS endpoint matches the canonical SP ACS URL (preventing
     * infinite redirect loops after GLPI 11 -> 12 /marketplace -> /plugins upgrades, #219),
     * guard against repeated unsolicited bounces on the same state, and redirect back to
     * the IdP once to complete the double-pass solicited flow.
     *
     * @param Request|null $request Incoming HTTP request for ACS URL path validation.
     * @return void
     */
    private function fetchRequestState(?Request $request = null): void
    {
        $inResponseTo = '';
        $destination = '';
        try {
            $docElement = $this->samlResponse->getXMLDocument()->documentElement;
            $inResponseTo = (string) $docElement->getAttribute('InResponseTo');
            $destination = (string) $docElement->getAttribute('Destination');
            if (empty($inResponseTo) && session_id() === '' && !headers_sent()) {
                session_id(bin2hex(random_bytes(16)));
            }
            $this->state = new LoginState($inResponseTo);
            LoginFlow::$activeState = $this->state;
        } catch (Throwable $e) {
            $this->printError(
                sprintf(__("Could not fetch loginState from database with error: <br><br>%s<br><br>See: %s for more information.", PLUGIN_NAME), $e, 'https://codeberg.org/QuinQuies/glpisaml/wiki/LoginState.php'),
                __('Samlsso->acs->init->LoginState::construct', PLUGIN_NAME)
            );
        }

        if (empty($inResponseTo) || empty($this->state->getSamlRequestId())) {
            $this->assertCanonicalAcsEndpointForUnsolicited($request, $destination);

            if ($this->state->getPhase() === LoginState::PHASE_SAML_ACS && $this->state->isUnsolicited()) {
                $expectedAcsUrl = samlsso_webdir(false) . \GlpiPlugin\Samlsso\Controller\SamlSsoController::ACS_ROUTE . '/' . (int) $this->idpId;
                $this->printError(
                    sprintf(
                        __('The Identity Provider returned a second consecutive SAML response without InResponseTo. Verify that your Identity Provider is configured for SP-initiated SAML and uses the canonical ACS URL: %s', PLUGIN_NAME),
                        $expectedAcsUrl
                    ),
                    __('Samlsso->acs->fetchRequestState->UnsolicitedLoopDetected', PLUGIN_NAME)
                );
            }

            try {
                if (session_id() === '' && !headers_sent()) {
                    session_id(bin2hex(random_bytes(16)));
                }
                if ($this->state->getStateId() <= 0) {
                    $this->state->writeState();
                }
                $this->state->setIdpId((int)$this->idpId);
                $this->state->setUnsolicited(true);
                $this->state->addLoginFlowTrace(['unsolicitedReauthRedirect' => 'idpId:' . (int)$this->idpId]);
            } catch (Throwable $e) {
                $this->printError(
                    sprintf(__("Could not fetch loginState from database with error: <br><br>%s<br><br>See: %s for more information.", PLUGIN_NAME), $e, 'https://codeberg.org/QuinQuies/glpisaml/wiki/LoginState.php'),
                    __('Samlsso->acs->init->LoginState::construct', PLUGIN_NAME)
                );
            }

            $expectedAcsUrl = samlsso_webdir(false) . \GlpiPlugin\Samlsso\Controller\SamlSsoController::ACS_ROUTE . '/' . (int) $this->idpId;
            \Toolbox::logInFile(
                PLUGIN_NAME . PLUGIN_SAMLSSO_LOGEVENTS,
                sprintf(
                    "IdP #%d response arrived without matching InResponseTo; initiating solicited re-authentication (expected ACS URL: %s)\n",
                    (int) $this->idpId,
                    $expectedAcsUrl
                )
            );
            $this->performSamlIdpRequest();
            return;
        }
    }

    /**
     * Fail closed instead of entering an infinite unsolicited redirect loop when an assertion
     * without InResponseTo arrives at a legacy or non-canonical ACS path (such as /marketplace/samlsso/...
     * after upgrading from GLPI 11 to GLPI 12, #219).
     *
     * @param Request|null $request     Incoming HTTP request.
     * @param string       $destination Optional SAMLResponse Destination attribute.
     * @return void
     */
    private function assertCanonicalAcsEndpointForUnsolicited(?Request $request, string $destination): void
    {
        $expectedWebDir = rtrim(samlsso_webdir(true), '/');
        if ($expectedWebDir === '') {
            return;
        }

        $expectedAcsUrl = samlsso_webdir(false) . \GlpiPlugin\Samlsso\Controller\SamlSsoController::ACS_ROUTE . '/' . (int) $this->idpId;
        $expectedAcsPath = rtrim((string) (parse_url($expectedAcsUrl, PHP_URL_PATH) ?: ''), '/');

        $receivedPath = '';
        if ($request !== null) {
            $receivedPath = rtrim($request->getPathInfo(), '/');
        }
        if ($receivedPath === '' && isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI'])) {
            $parsedReqPath = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
            $receivedPath = is_string($parsedReqPath) ? rtrim($parsedReqPath, '/') : '';
        }

        $destinationPath = '';
        if ($destination !== '') {
            $parsedDestPath = parse_url($destination, PHP_URL_PATH);
            $destinationPath = is_string($parsedDestPath) ? rtrim($parsedDestPath, '/') : '';
        }

        $requestMismatch = $receivedPath !== '' && !str_starts_with($receivedPath, $expectedWebDir . '/');
        $destinationMismatch = $destinationPath !== ''
            && $expectedAcsPath !== ''
            && $destinationPath !== $expectedAcsPath
            && !str_starts_with($destinationPath, $expectedWebDir . '/');

        if ($requestMismatch || $destinationMismatch) {
            $reportedTarget = $destination !== '' ? $destination : $receivedPath;
            $this->printError(
                sprintf(
                    __('SAML response arrived without InResponseTo at non-canonical ACS endpoint "%1$s", while this GLPI instance expects "%2$s". Please update the ACS, SLO, and Metadata URLs in your Identity Provider configuration (note: GLPI 12+ serves plugins under /plugins/samlsso/).', PLUGIN_NAME),
                    $reportedTarget,
                    $expectedAcsUrl
                ),
                __('Samlsso->acs->fetchRequestState->AcsEndpointMismatch', PLUGIN_NAME)
            );
        }
    }

    /**
     * This method asserts the provided samlResponse
     * and perform a callback to the loginFlow to authorize
     * the user if the samlResponse is valid.
     *
     * @return void
     * @since 1.0.0
     */
    public function assertSaml(): void
    {
        $this->validateSamlDocumentEnvelope();

        if ($this->state->getPhase() == LoginState::PHASE_TIMED_OUT) {
            $this->handleRequestTimeout();
        }

        $this->assertUniqueSamlResponseAndClaim();

        if ($this->state->getPhase() != LoginState::PHASE_SAML_ACS) {
            $this->rejectPhaseMismatchAfterClaim();
        }

        try {
            $this->state->setPhase(LoginState::PHASE_SAML_AUTH);
        } catch (Throwable $e) {
            $this->printError(
                __('An error occured while trying to update the login phase to LoginState::PHASE_SAML_AUTH into the LoginState database. Review the saml log for more details', PLUGIN_NAME),
                __('LoginState', PLUGIN_NAME),
                "The following error was reported: $e"
            );
        }

        $this->performGlpiLogin($this->samlResponse, $this->state);
    }

    /**
     * Validate the SAMLResponse signature, envelope, and SubjectConfirmationData/@InResponseTo binding.
     *
     * @return void
     */
    private function validateSamlDocumentEnvelope(): void
    {
        try {
            $expectedRequestId = $this->state->getSamlRequestId();
            if ($expectedRequestId === '' || !$this->samlResponse->isValid($expectedRequestId)) {
                $errorStr = $this->samlResponse->getError(false) ?: '';
                $this->printError(
                    __('Validation of the samlResponse document failed', PLUGIN_NAME),
                    __('Samlsso->acs->assertSaml->SamlResponse::isValid', PLUGIN_NAME),
                    $errorStr . $this->buildSamlValidationSuggestion($errorStr)
                );
            }

            $this->validateSubjectConfirmationInResponseTo($expectedRequestId);
        } catch (Throwable $e) {
            $errorMsg = $e->getMessage() ?: '';
            $this->printError(
                __('Validation of the samlResponse document failed with a critical error', PLUGIN_NAME),
                __('Samlsso->acs->assertSaml->SamlResponse::isValid', PLUGIN_NAME),
                $errorMsg . $this->buildSamlValidationSuggestion($errorMsg)
            );
        }
    }

    /**
     * Enforce SubjectConfirmationData/@InResponseTo matching on assertion nodes when present.
     *
     * @param string $expectedRequestId Registered outbound AuthnRequest ID.
     * @return void
     */
    private function validateSubjectConfirmationInResponseTo(string $expectedRequestId): void
    {
        $xmlDoc = $this->samlResponse->getXMLDocument();
        if (!($xmlDoc instanceof \DOMDocument)) {
            return;
        }

        $xpath = new \DOMXPath($xmlDoc);
        $xpath->registerNamespace('saml', 'urn:oasis:names:tc:SAML:2.0:assertion');
        $scdNodes = $xpath->query('//saml:Assertion/saml:Subject/saml:SubjectConfirmation/saml:SubjectConfirmationData');
        if ($scdNodes === false || $scdNodes->length === 0) {
            return;
        }

        foreach ($scdNodes as $scdNode) {
            if ($scdNode instanceof \DOMElement) {
                $scdInResponseTo = (string) $scdNode->getAttribute('InResponseTo');
                if ($scdInResponseTo === '' || !hash_equals($expectedRequestId, $scdInResponseTo)) {
                    $this->printError(
                        __('Validation of the samlResponse document failed', PLUGIN_NAME),
                        __('Samlsso->acs->assertSaml->SubjectConfirmationData::InResponseTo', PLUGIN_NAME),
                        'The SubjectConfirmationData InResponseTo attribute is missing or does not match the expected RequestID.'
                    );
                }
            }
        }
    }

    /**
     * Map common php-saml validation error messages to actionable administrator suggestions.
     *
     * @param string $errorMessage Underlying php-saml or exception message.
     * @return string Translated suggestion suffix or empty string.
     */
    private function buildSamlValidationSuggestion(string $errorMessage): string
    {
        if ($errorMessage === '') {
            return '';
        }
        if (stripos($errorMessage, 'not encrypted') !== false) {
            return __(" (Suggestion: check 'Want Assertions Encrypted' under Inbound Security in the Security tab)", PLUGIN_NAME);
        }
        if (stripos($errorMessage, 'not signed') !== false) {
            if (stripos($errorMessage, 'Message') !== false) {
                return __(" (Suggestion: check 'Want Messages Signed' under Inbound Security in the Security tab)", PLUGIN_NAME);
            }
            if (stripos($errorMessage, 'assertion') !== false) {
                return __(" (Suggestion: check 'Want Assertions Signed' under Inbound Security in the Security tab)", PLUGIN_NAME);
            }
            if (stripos($errorMessage, 'NameID') !== false) {
                return __(" (Suggestion: check 'Want NameID Signed' under Inbound Security in the Security tab)", PLUGIN_NAME);
            }
        }
        if (stripos($errorMessage, 'Signature validation failed') !== false || stripos($errorMessage, 'signature') !== false) {
            return __(' (Suggestion: verify the Identity Provider Certificates configuration)', PLUGIN_NAME);
        }
        if (stripos($errorMessage, 'InResponseTo') !== false) {
            return __(' (Suggestion: check proxy settings or ensure request timeout has not expired)', PLUGIN_NAME);
        }

        return '';
    }

    /**
     * Verify ResponseID/AssertionID uniqueness for replay protection and claim it atomically.
     *
     * @return void
     */
    private function assertUniqueSamlResponseAndClaim(): void
    {
        $currentResponseId = $this->samlResponse->getId();
        $currentAssertionId = method_exists($this->samlResponse, 'getAssertionId')
            ? (string) $this->samlResponse->getAssertionId()
            : '';

        if (
            empty($currentResponseId) ||
            $this->state->getPhase() != LoginState::PHASE_SAML_ACS ||
            !empty($this->state->getSamlResponseId()) ||
            !$this->state->checkResponseIdUnique($currentResponseId) ||
            ($currentAssertionId !== '' && !$this->state->checkResponseIdUnique($currentAssertionId))
        ) {
            $this->rejectReplayedSamlResponse();
            return;
        }

        $this->claimSamlResponseId($currentResponseId);
    }

    /**
     * Abort ACS processing when a SAMLResponse replay or invalid phase is detected.
     *
     * @return void
     */
    private function rejectReplayedSamlResponse(): void
    {
        $rawXml = (string) $this->samlResponse->getXMLDocument()->saveXML();
        $responseXml = $this->debug ? $rawXml : ConfigEntity::anonymizeXml($rawXml);

        $this->printError(
            sprintf(
                __('It looks like this samlResponse has already been used to authenticate a different user. Maybe an error occurred and you pressed F5 and accidently resend the samlResponse that is already registered as processed. For security reasons we can not allow processed samlResponses to be processed again. Please login again to generate a new samlResponse. Sorry for any inconvenience. If the problem presists, then please contact your administrator. See: %s for more information', PLUGIN_NAME),
                'https://codeberg.org/QuinQuies/glpisaml/wiki/LoginState.php'
            ),
            __('Samlsso->acs->assertSaml->LoginState::checkResponseIdUnique', PLUGIN_NAME),
            Acs::EXTENDED_HEADER .
                "samlResponse with registered ID was replayed in acs.php. Possibly the user pressed F5 when encountering a different error or the response was send successively to the acs\n\n" .
                Acs::SERVER_OBJ . $this->getSafeServerContext() . "\n\n" .
                Acs::STATE_OBJ . var_export($this->state->getSafeStateForLogging($this->debug), true) . "\n\n" .
                Acs::RESPONSE_OBJ . $responseXml . "\n\n" .
                Acs::EXTENDED_FOOTER . "\n"
        );
    }

    /**
     * Persist the claimed ResponseID and update the anonymized XML structure record.
     *
     * @param string $currentResponseId SAMLResponse ID attribute value.
     * @return void
     */
    private function claimSamlResponseId(string $currentResponseId): void
    {
        try {
            if (!$this->state->setSamlResponseId($currentResponseId)) {
                throw new \RuntimeException('Failed to claim SAML response ID for current login state.');
            }

            $xml = $this->samlResponse->getXMLDocument()->saveXML();
            $anonymizedXml = ConfigEntity::anonymizeXml($xml);
            $this->configEntity->updateXmlStructure($anonymizedXml);
        } catch (Throwable $e) {
            $this->printError(
                __('An error occured while trying to update the samlResponseId into the LoginState database. Review the saml log for more details', PLUGIN_NAME),
                __('Samlsso->acs->assertSaml->LoginState::setSamlResponseId', PLUGIN_NAME),
                "The following error was reported: $e"
            );
        }
    }

    /**
     * Abort ACS processing when state phase transitioned concurrently after ResponseID registration.
     *
     * @return void
     */
    private function rejectPhaseMismatchAfterClaim(): void
    {
        $this->printError(
            sprintf(
                __('GLPI did not expect an assertion from this Idp. The most likely reason is a race condition causing an inconsistant loginState in the database or software bug. Please login again via the GLPI-interface. Sorry for the inconvenience. See: %s for more information', PLUGIN_NAME),
                'https://github.com/DonutsNL/samlsso/wiki/Unsollicited-%E2%80%90-IdP-initiated-login-flows'
            ),
            __('Samlsso->acs->assertSaml->PhaseMismatched', PLUGIN_NAME),
            Acs::EXTENDED_HEADER .
                sprintf(
                    __("Unexpected assertion triggered while session was in a different phase then expected (2). This error was triggered by external source with address:%s. Possible causes include race-conditions or parallel calls using the same samlResponse.\n", PLUGIN_NAME),
                    (string) ($_SERVER['REMOTE_ADDR'] ?? 'UNKNOWN')
                ) .
                Acs::STATE_OBJ . var_export($this->state->getSafeStateForLogging($this->debug), true) . "\n\n" .
                Acs::EXTENDED_FOOTER . "\n"
        );
    }

    /**
     * Rejects a SAML response whose request_timeout has elapsed, queues a clear
     * error message, and redirects the user to the GLPI login page with noAuto=1.
     *
     * @return never
     */
    protected function handleRequestTimeout(): never
    {
        global $CFG_GLPI;

        $errorMsg = __('Your SAML authentication request timed out. Please try logging in again.', PLUGIN_NAME);
        \Toolbox::logInFile(PLUGIN_NAME . '-errors', $errorMsg . "\n", true);

        try {
            if ($this->state !== null && $this->state->getStateId() > 0) {
                $this->state->addLoginFlowTrace(['staleTimeout' => $errorMsg]);
                $this->state->setPhase(LoginState::PHASE_TIMED_OUT);
            }
        } catch (Throwable $e) {
            // Ignore state persistence failure during timeout redirect
        }

        if (self::$throwOnError) {
            throw new \Exception($errorMsg);
        }

        ini_set('session.use_cookies', '1');
        if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) {
            \Session::start();
        }
        \Session::addMessageAfterRedirect($errorMsg, false, ERROR);

        $baseUrl = rtrim((string)($CFG_GLPI['url_base'] ?? ''), '/');
        \Html::redirect($baseUrl . '/index.php?noAuto=1');
    }

    /**
     * Return safe request attributes for logging without leaking sensitive environment or header values.
     *
     * @return string
     */
    private function getSafeServerContext(): string
    {
        $allowed = [
            'REQUEST_METHOD',
            'REMOTE_ADDR',
            'SERVER_NAME',
            'SERVER_PORT',
            'REQUEST_URI',
            'HTTP_HOST',
            'HTTP_USER_AGENT',
        ];

        $safe = [];
        foreach ($allowed as $key) {
            if (isset($_SERVER[$key])) {
                $safe[$key] = $_SERVER[$key];
            }
        }

        return var_export($safe, true);
    }
}

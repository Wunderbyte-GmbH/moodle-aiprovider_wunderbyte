<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace aiprovider_wunderbyte;

use core\http_client;
use core_ai\process_base;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;

/**
 * Base processor for Wunderbyte OpenAI-compatible endpoints.
 *
 * @package    aiprovider_wunderbyte
 * @copyright  2026 Wunderbyte GmbH
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class abstract_processor extends process_base {
    /** @var string Host of the Wunderbyte gateway, the only service that reads the request metadata of this plugin. */
    protected const GATEWAY_HOST = 'llm.wunderbyte.at';

    /**
     * Get the endpoint URI.
     *
     * @return UriInterface
     */
    protected function get_endpoint(): UriInterface {
        return new Uri((string)$this->provider->actionconfig[$this->action::class]['settings']['endpoint']);
    }

    /**
     * Whether the endpoint of this action belongs to the Wunderbyte gateway.
     *
     * @return bool
     */
    protected function endpoint_is_the_gateway(): bool {
        return strtolower($this->get_endpoint()->getHost()) === self::GATEWAY_HOST;
    }

    /**
     * Get the model name.
     *
     * @return string
     */
    protected function get_model(): string {
        return (string)($this->provider->actionconfig[$this->action::class]['settings']['model'] ?? '');
    }

    /**
     * Get extra model settings.
     *
     * @return array
     */
    protected function get_model_settings(): array {
        $settings = $this->provider->actionconfig[$this->action::class]['settings'];
        // Merge the free-form extra parameters (JSON, e.g. {"max_tokens": 500}) into the settings so they
        // are spread into the request body — this is how a hard output cap is enforced at the provider.
        if (!empty($settings['modelextraparams'])) {
            $params = json_decode($settings['modelextraparams'], true);
            if (is_array($params)) {
                foreach ($params as $key => $value) {
                    $settings[$key] = $value;
                }
            }
        }
        // Strip control/meta keys that are NOT model parameters before they get spread into the request
        // body: model/endpoint/systeminstruction are consumed separately, providerid is a Moodle-internal
        // form field that must never reach the LLM API (OpenAI-style endpoints reject it outright with
        // "Unknown parameter: 'providerid'", which empties the response — e.g. the gpt-5-mini route), and
        // modelextraparams is the raw JSON container, already unpacked above.
        unset(
            $settings['model'],
            $settings['endpoint'],
            $settings['systeminstruction'],
            $settings['providerid'],
            $settings['modelextraparams'],
        );
        return $settings;
    }

    /**
     * Get the system instruction: the one set on the provider instance, empty by default.
     *
     * The provider sends no instruction of its own. Every caller brings its complete prompt, so switching a caller to
     * another action changes the model, never the model's input (George 2026-09-30, Wunderbyte-GmbH/Wunderbyte-GmbH#2505).
     *
     * @return string
     */
    protected function get_system_instruction(): string {
        return (string)($this->provider->actionconfig[$this->action::class]['settings']['systeminstruction'] ?? '');
    }

    /**
     * Create the request object.
     *
     * @param string $userid The user id.
     * @return RequestInterface
     */
    abstract protected function create_request_object(string $userid): RequestInterface;

    /**
     * Handle a successful response.
     *
     * @param ResponseInterface $response The response.
     * @return array
     */
    abstract protected function handle_api_success(ResponseInterface $response): array;

    /**
     * Identify this site and the request role in the request payload via LiteLLM request metadata.
     *
     * Only a request to the Wunderbyte gateway carries the metadata. Another OpenAI-compatible service has no use
     * for it, a strict one refuses the request (the OpenAI chat API accepts `metadata` only together with `store`),
     * and the URL of the site has no reason to leave for it. A request to any other host is returned unchanged.
     *
     * The proxy uses metadata.moodle_site to attribute API keys to the Moodle sites
     * actually using them (key management and support) - no separate call, the value
     * rides on the requests that are sent anyway. The transmission is documented in
     * the privacy provider and in README "Data and privacy".
     *
     * metadata.action names the action that sends the request (planner_decide, planner_construct,
     * generate_agent_reply, generate_text, ...). The gateway applies request parameters such as
     * JSON mode per deployment and per role from this value, so model knowledge stays at the
     * gateway and no model parameter has to live in a provider instance (#2537).
     *
     * @param RequestInterface $request
     * @return RequestInterface
     */
    protected function attach_site_metadata(RequestInterface $request): RequestInterface {
        global $CFG;

        if (!$this->endpoint_is_the_gateway()) {
            return $request;
        }

        $body = json_decode((string)$request->getBody());
        if (!is_object($body)) {
            return $request;
        }
        $metadata = (array)($body->metadata ?? []);
        $metadata['moodle_site'] = (string)$CFG->wwwroot;
        $metadata['action'] = $this->action::get_basename();
        $body->metadata = (object)$metadata;

        return $request->withBody(\GuzzleHttp\Psr7\Utils::streamFor(json_encode($body)));
    }

    #[\Override]
    protected function query_ai_api(): array {
        $request = $this->create_request_object(
            userid: $this->provider->generate_userid($this->action->get_configuration('userid')),
        );
        $request = $this->attach_site_metadata($request);
        $request = $this->provider->add_authentication_headers($request);

        $client = \core\di::get(http_client::class);
        try {
            $response = $client->send($request, [
                'base_uri' => $this->get_endpoint(),
                RequestOptions::HTTP_ERRORS => false,
            ]);
        } catch (RequestException $e) {
            return $this->build_error_details((int)$e->getCode(), $e->getMessage());
        }

        if ($response->getStatusCode() === 200) {
            return $this->handle_api_success($response);
        }

        return $this->handle_api_error($response);
    }

    /**
     * Handle an API error.
     *
     * @param ResponseInterface $response The response.
     * @return array
     */
    protected function handle_api_error(ResponseInterface $response): array {
        $status = $response->getStatusCode();

        // Rate limit (429) or temporary overload (503): the user is not at fault and the
        // condition is transient. Show ONE clear, localized, actionable message instead of
        // a generic provider error. We return the curated string directly (core_ai hides
        // the provider message in non-developer mode), so the user always gets the guidance.
        if ($status === 429 || $status === 503) {
            $message = get_string('error:busy', 'aiprovider_wunderbyte');
            return [
                'success' => false,
                'errorcode' => $status,
                'error' => $message,
                'errormessage' => $message,
            ];
        }

        if ($status >= 500 && $status < 600) {
            $errormessage = $response->getReasonPhrase();
        } else {
            $bodyobj = json_decode($response->getBody()->getContents());
            $errormessage = $bodyobj->error->message ?? $response->getReasonPhrase();
        }

        return $this->build_error_details($status, (string)$errormessage);
    }

    /**
     * Build the error-details array for a failed call.
     *
     * \core_ai\error\factory only exists on newer Moodle cores — the same compatibility class
     * as the get_error() guard (agent commit 70d7ce8d) and the $error named-parameter fix
     * (Wunderbyte-GmbH#2187). Older cores such as Moodle 5.0 get the plain array shape that
     * core_ai consumes either way, matching the curated 429/503 branch above. Without this
     * guard every failed call fatals with "Class not found", masking the real error.
     *
     * @param int $errorcode HTTP status or exception code.
     * @param string $errormessage Human-readable error message.
     * @return array
     */
    protected function build_error_details(int $errorcode, string $errormessage): array {
        if (class_exists(\core_ai\error\factory::class)) {
            return \core_ai\error\factory::create($errorcode, $errormessage)->get_error_details();
        }
        return [
            'success' => false,
            'errorcode' => $errorcode,
            'error' => $errormessage,
            'errormessage' => $errormessage,
        ];
    }
}

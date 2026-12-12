<?php

namespace App\Http\Requests;

use App\Models\ServerSection;
use App\Models\Site;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Schema v1 of the agent snapshot. Only validated keys are kept, so anything
 * outside this schema is dropped before it reaches the database.
 */
class InventoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The global TrimStrings / ConvertEmptyStringsToNull middleware would rewrite `data` and
     * `source_errors` ("" becomes null, padded strings are trimmed), so a set-but-empty value like
     * `disable_functions` would look absent and the stored data would no longer match its sha256.
     * The sections are therefore taken from the raw body.
     */
    protected function prepareForValidation(): void
    {
        $raw = json_decode($this->getContent(), true);
        if (is_array($raw) && array_key_exists('sections', $raw)) {
            $this->merge(['sections' => $raw['sections']]);
        }
        unset($raw);
    }

    public function rules(): array
    {
        $name = ['nullable', 'string', 'max:255'];
        $path = ['nullable', 'string', 'max:1024'];
        // A section that is not null must carry its lists, but they may be
        // empty: Apache without vhosts, MySQL without grants are real cases.
        $listOf = fn (string $section, int $max) => $this->input($section) === null
            ? ['prohibited']
            : ['present', 'array', "max:{$max}"];

        return [...$this->baseRules($name, $path, $listOf), ...$this->sectionRules()];
    }

    /**
     * Added by agent 0.5.0, optional. Rules are listed per known section name (no wildcard) and
     * `data` is only checked to be an array: the central never interprets it, and walking
     * thousands of nested rows would be costly. Unknown section names are never validated, so
     * they are dropped from validated().
     */
    private function sectionRules(): array
    {
        $rules = ['sections' => ['sometimes', 'nullable', 'array']];
        foreach (ServerSection::NAMES as $section) {
            $key = "sections.{$section}";
            $rules += [
                $key => ['sometimes', 'array'],
                "{$key}.collected_at" => ['nullable', 'date'],
                "{$key}.sha256" => [
                    Rule::requiredIf(fn () => data_get($this->input('sections'), "{$section}.data") !== null),
                    'nullable', 'string', 'regex:/^[0-9a-f]{64}$/',
                ],
                "{$key}.error" => ['nullable', 'string', 'max:4000'],
                "{$key}.source_errors" => ['sometimes', 'nullable', 'array', 'max:500'],
                "{$key}.data" => ['nullable', 'array'],
            ];
        }

        return $rules;
    }

    private function baseRules(array $name, array $path, \Closure $listOf): array
    {
        return [
            'schema_version' => ['required', 'integer', Rule::in([1])],
            'collected_at' => ['required', 'date'],
            'agent_version' => ['nullable', 'string', 'max:32'],

            'server' => ['required', 'array'],
            'server.hostname' => ['required', 'string', 'max:255'],
            'server.fqdn' => $name,
            'server.machine_id' => ['nullable', 'string', 'max:64'],
            'server.primary_ip' => ['nullable', 'ip'],
            // Agent 0.10; absent from older agents.
            'server.primary_ipv6' => ['nullable', 'ipv6'],
            'server.os' => $name,
            'server.kernel' => $name,
            'server.virtualization' => ['nullable', 'string', 'max:64'],
            'server.interfaces' => ['present', 'array', 'max:64'],
            'server.interfaces.*.name' => ['required', 'string', 'max:64'],
            'server.interfaces.*.addresses' => ['present', 'array', 'max:64'],
            'server.interfaces.*.addresses.*' => ['string', 'max:64'],

            'apache' => ['present', 'nullable', 'array'],
            'apache.version' => $name,
            'apache.sites' => $listOf('apache', 2000),
            'apache.sites.*.server_name' => $name,
            'apache.sites.*.aliases' => ['present', 'array', 'max:200'],
            'apache.sites.*.aliases.*' => ['string', 'max:255'],
            'apache.sites.*.port' => ['nullable', 'integer', 'between:1,65535'],
            'apache.sites.*.https' => ['required', 'boolean'],
            'apache.sites.*.cert_expires_at' => ['nullable', 'date'],
            'apache.sites.*.type' => ['required', Rule::in(array_keys(Site::TYPES))],
            'apache.sites.*.document_root' => $path,
            'apache.sites.*.app_dir' => $path,
            'apache.sites.*.upstream' => $path,
            'apache.sites.*.php_version' => ['nullable', 'string', 'max:16'],
            'apache.sites.*.system_user' => ['nullable', 'string', 'max:64'],
            'apache.sites.*.system_group' => ['nullable', 'string', 'max:64'],
            'apache.sites.*.owner_user' => ['nullable', 'string', 'max:64'],
            'apache.sites.*.owner_group' => ['nullable', 'string', 'max:64'],
            'apache.sites.*.process_manager' => $name,
            'apache.sites.*.config_file' => $path,
            'apache.sites.*.partial' => ['required', 'boolean'],
            'apache.sites.*.db_refs' => ['present', 'array', 'max:20'],
            'apache.sites.*.db_refs.*.db_name' => ['required', 'string', 'max:64'],
            'apache.sites.*.db_refs.*.db_user' => ['nullable', 'string', 'max:80'],
            'apache.sites.*.db_refs.*.db_host' => $name,
            'apache.sites.*.db_refs.*.source' => $path,
            // Added after agent 0.1.0: optional, so older agents are still accepted.
            'apache.sites.*.technologies' => ['sometimes', 'array', 'max:20'],
            'apache.sites.*.technologies.*.name' => ['required', 'string', 'max:64'],
            'apache.sites.*.technologies.*.version' => ['nullable', 'string', 'max:32'],

            'node' => ['sometimes', 'nullable', 'array'],
            'node.apps' => $listOf('node', 500),
            'node.apps.*.name' => $name,
            'node.apps.*.version' => ['nullable', 'string', 'max:32'],
            'node.apps.*.node_version' => ['nullable', 'string', 'max:32'],
            'node.apps.*.listen' => ['present', 'array', 'max:64'],
            'node.apps.*.listen.*.address' => ['required', 'string', 'max:64'],
            'node.apps.*.listen.*.port' => ['required', 'integer', 'between:1,65535'],
            'node.apps.*.user' => ['nullable', 'string', 'max:64'],
            'node.apps.*.group' => ['nullable', 'string', 'max:64'],
            'node.apps.*.app_dir' => $path,
            'node.apps.*.process_manager' => $name,
            'node.apps.*.technologies' => ['present', 'array', 'max:20'],
            'node.apps.*.technologies.*.name' => ['required', 'string', 'max:64'],
            'node.apps.*.technologies.*.version' => ['nullable', 'string', 'max:32'],

            // Added by agent 0.3.0: optional, so older agents are still accepted.
            'docker' => ['sometimes', 'nullable', 'array'],
            'docker.version' => ['nullable', 'string', 'max:32'],
            'docker.containers' => $listOf('docker', 1000),
            'docker.containers.*.id' => ['required', 'string', 'regex:/^[0-9a-f]{12,64}$/'],
            'docker.containers.*.name' => ['required', 'string', 'max:255'],
            'docker.containers.*.image' => $name,
            'docker.containers.*.image_version' => ['nullable', 'string', 'max:64'],
            'docker.containers.*.state' => ['nullable', 'string', 'max:32'],
            'docker.containers.*.ports' => ['present', 'array', 'max:128'],
            'docker.containers.*.ports.*.address' => ['required', 'string', 'max:64'],
            'docker.containers.*.ports.*.port' => ['required', 'integer', 'between:1,65535'],
            'docker.containers.*.ports.*.container_port' => ['nullable', 'integer', 'between:1,65535'],
            'docker.containers.*.ports.*.protocol' => ['nullable', 'string', 'max:8'],
            'docker.containers.*.compose_project' => $name,
            'docker.containers.*.compose_service' => $name,
            'docker.containers.*.compose_dir' => $path,
            'docker.containers.*.restart_policy' => ['nullable', 'string', 'max:32'],
            'docker.containers.*.started_at' => ['nullable', 'date'],

            // Added by agent 0.4.0: optional, so older agents are still accepted.
            'ufw' => ['sometimes', 'nullable', 'array'],
            'ufw.status' => ['nullable', 'string', 'max:16'],
            'ufw.logging' => ['nullable', 'string', 'max:32'],
            'ufw.default_incoming' => ['nullable', 'string', 'max:16'],
            'ufw.default_outgoing' => ['nullable', 'string', 'max:16'],
            'ufw.default_routed' => ['nullable', 'string', 'max:16'],
            'ufw.rules' => $listOf('ufw', 2000),
            'ufw.rules.*.to' => ['required', 'string', 'max:255'],
            'ufw.rules.*.action' => ['required', 'string', 'max:16'],
            'ufw.rules.*.from' => ['required', 'string', 'max:255'],
            'ufw.rules.*.ipv6' => ['required', 'boolean'],
            'ufw.rules.*.comment' => $name,

            'mysql' => ['present', 'nullable', 'array'],
            'mysql.version' => $name,
            'mysql.databases' => $listOf('mysql', 10000),
            'mysql.databases.*.name' => ['required', 'string', 'max:64'],
            'mysql.databases.*.size_bytes' => ['required', 'integer', 'min:0'],
            'mysql.users' => $listOf('mysql', 10000),
            'mysql.users.*.user' => ['present', 'nullable', 'string', 'max:80'],
            // MariaDB roles live in mysql.user with an empty host.
            'mysql.users.*.host' => ['present', 'nullable', 'string', 'max:255'],
            'mysql.grants' => $listOf('mysql', 50000),
            'mysql.grants.*.user' => ['present', 'nullable', 'string', 'max:80'],
            'mysql.grants.*.host' => ['present', 'nullable', 'string', 'max:255'],
            'mysql.grants.*.database' => ['nullable', 'string', 'max:64'],
            'mysql.grants.*.privileges' => ['required', 'array', 'max:256'],
            'mysql.grants.*.privileges.*' => ['string', 'max:64'],
            'mysql.grants.*.global' => ['required', 'boolean'],

            'errors' => ['present', 'array', 'max:500'],
            'errors.*.collector' => ['required', 'string', 'max:32'],
            'errors.*.message' => ['required', 'string', 'max:4000'],
        ];
    }
}

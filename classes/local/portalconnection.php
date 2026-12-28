<?php
// This file is part of Moodle - https://moodle.org/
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

namespace local_ceduanalytics\local;

/**
 * Connection with the portal (WordPress): creates and removes everything the web service needs, in one step.
 *
 * The portal receives a single code with the address, the token and the shared key. The account and the role exist only
 * for this and are deleted when the connection is removed. Callers check moodle/site:config.
 *
 * @package    local_ceduanalytics
 * @copyright  2026 Alexandre Marques <https://alxmqsjr.com.br>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class portalconnection {
    /** @var string Short name of the web service (db/services.php). */
    const SERVICE = 'local_ceduanalytics_portal';

    /** @var string Short name of the role. */
    const ROLE = 'ceduportal';

    /** @var string[] The only permissions of the account. */
    const CAPABILITIES = ['local/ceduanalytics:portalexport', 'webservice/rest:use'];

    /** @var int Version of the connection code, checked by the portal. */
    const CODE = 1;

    /**
     * Whether an IP restriction is valid: addresses or ranges separated by commas, or nothing.
     *
     * @param string $ips
     * @return bool
     */
    public static function valid_ips(string $ips): bool {
        foreach ($ips === '' ? [] : explode(',', $ips) as $ip) {
            $ip = trim($ip);
            if (
                !\core\ip_utils::is_ip_address($ip) && !\core\ip_utils::is_ipv4_range($ip) &&
                !\core\ip_utils::is_ipv6_range($ip)
            ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Prepare the account, the role and the service and create a new token and key. The previous code stops working.
     *
     * @param string $ips addresses the portal calls from (see valid_ips()); empty: any
     */
    public static function connect(string $ips = ''): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/webservice/lib.php');
        $context = \context_system::instance();
        if (empty($CFG->enablewebservices)) {
            set_config('enablewebservices', 1);
        }
        \core\plugininfo\webservice::enable_plugin('rest', 1);

        $roleid = $DB->get_field('role', 'id', ['shortname' => self::ROLE]);
        if (!$roleid) {
            $roleid = create_role(get_string('portal_role', 'local_ceduanalytics'), self::ROLE, '');
            set_role_contextlevels($roleid, [CONTEXT_SYSTEM]);
        }
        foreach (self::CAPABILITIES as $capability) {
            assign_capability($capability, CAP_ALLOW, $roleid, $context->id, true);
        }

        $user = self::user() ?? self::create_user();
        self::fill_required_fields((int)$user->id);
        role_assign($roleid, $user->id, $context->id);

        $service = $DB->get_record('external_services', ['shortname' => self::SERVICE], '*', MUST_EXIST);
        $DB->set_field('external_services', 'enabled', 1, ['id' => $service->id]);
        $DB->delete_records('external_services_users', ['externalserviceid' => $service->id]);
        (new \webservice())->add_ws_authorised_user((object)['externalserviceid' => $service->id, 'userid' => $user->id]);
        $DB->delete_records('external_tokens', ['externalserviceid' => $service->id]);
        \core_external\util::generate_token(EXTERNAL_TOKEN_PERMANENT, $service, $user->id, $context, 0, $ips);
        set_config('portalkey', bin2hex(random_bytes(32)), 'local_ceduanalytics');
    }

    /**
     * Remove the connection and everything received from the portal. Web services stay on: others may use them.
     */
    public static function disconnect(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/user/lib.php');
        $serviceid = $DB->get_field('external_services', 'id', ['shortname' => self::SERVICE]);
        if ($serviceid) {
            $DB->delete_records('external_tokens', ['externalserviceid' => $serviceid]);
            $DB->delete_records('external_services_users', ['externalserviceid' => $serviceid]);
        }
        if ($user = self::user()) {
            user_delete_user($user);
        }
        if ($roleid = $DB->get_field('role', 'id', ['shortname' => self::ROLE])) {
            delete_role($roleid);
        }
        foreach (['portalkey', 'portaluserid', 'portaltotals'] as $name) {
            unset_config($name, 'local_ceduanalytics');
        }
        $DB->delete_records('local_ceduanalytics_campaign');
    }

    /**
     * Code pasted in the portal: address, token and key.
     *
     * @return string '' when there is no connection
     */
    public static function code(): string {
        global $CFG;
        $token = self::token();
        if (!$token || !portal::enabled()) {
            return '';
        }
        $json = json_encode(['v' => self::CODE, 'url' => $CFG->wwwroot, 'token' => $token->token,
            'key' => get_config('local_ceduanalytics', 'portalkey')], JSON_UNESCAPED_SLASHES);
        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /**
     * Token of the connection.
     *
     * @return \stdClass|null
     */
    public static function token(): ?\stdClass {
        global $DB;
        return $DB->get_record_sql('SELECT t.*
              FROM {external_tokens} t
              JOIN {external_services} s ON s.id = t.externalserviceid
             WHERE s.shortname = ?
          ORDER BY t.id DESC', [self::SERVICE], IGNORE_MULTIPLE) ?: null;
    }

    /**
     * What would make the portal fail, checked one by one.
     *
     * @return bool[] key of the string portal_check_<key> => ok
     */
    public static function checks(): array {
        global $CFG, $DB;
        $token = self::token();
        $user = $token ? $DB->get_record('user', ['id' => $token->userid, 'deleted' => 0, 'suspended' => 0]) : null;
        $context = \context_system::instance();
        return [
            'https' => is_https() || preg_match('~^http://(localhost|127\.0\.0\.1)([:/]|$)~', $CFG->wwwroot) === 1,
            'webservices' => !empty($CFG->enablewebservices) &&
                in_array('rest', explode(',', (string)($CFG->webserviceprotocols ?? ''))) &&
                $DB->record_exists('external_services', ['shortname' => self::SERVICE, 'enabled' => 1]),
            'account' => $user && has_all_capabilities(self::CAPABILITIES, $context, $user) && !user_not_fully_set_up($user),
            'token' => $token && (!$token->validuntil || $token->validuntil > time()),
        ];
    }

    /**
     * The account created by connect().
     *
     * @return \stdClass|null
     */
    protected static function user(): ?\stdClass {
        global $DB;
        $id = (int)get_config('local_ceduanalytics', 'portaluserid');
        return $id ? ($DB->get_record('user', ['id' => $id, 'deleted' => 0, 'auth' => 'webservice']) ?: null) : null;
    }

    /**
     * Create the account: it only works through web services and receives no messages.
     *
     * @return \stdClass
     */
    protected static function create_user(): \stdClass {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/user/lib.php');
        // A new name each time: Moodle keeps the names of deleted accounts.
        $username = 'ceduportal_' . \core_text::strtolower(random_string(8));
        $id = user_create_user((object)[
            'username' => $username, 'auth' => 'webservice', 'confirmed' => 1, 'mnethostid' => $CFG->mnet_localhost_id,
            'firstname' => get_string('portal_role', 'local_ceduanalytics'), 'lastname' => 'CEdu Analytics',
            'email' => $username . '@example.invalid', 'emailstop' => 1,
        ], false);
        set_config('portaluserid', $id, 'local_ceduanalytics');
        return $DB->get_record('user', ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * Fill the required profile fields of the account: Moodle refuses the web service of an incomplete profile.
     *
     * @param int $userid
     */
    protected static function fill_required_fields(int $userid): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/user/profile/lib.php');
        foreach (profile_get_user_fields_with_data($userid) as $field) {
            if (!$field->is_required() || !$field->is_empty()) {
                continue;
            }
            // Written directly: the value is a placeholder and would not pass the validation of some fields.
            $row = ['userid' => $userid, 'fieldid' => $field->fieldid];
            $DB->delete_records('user_info_data', $row);
            $value = in_array($field->field->datatype, ['checkbox', 'datetime']) ? '1' : '-';
            $DB->insert_record('user_info_data', (object)($row + ['data' => $value, 'dataformat' => FORMAT_PLAIN]));
        }
    }
}

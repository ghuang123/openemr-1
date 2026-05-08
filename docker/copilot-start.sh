#!/bin/sh
# Clinical Co-Pilot Railway startup script.
# Replaces the openemr/openemr:latest auto-setup path, which crashes on
# Railway because its ccdaservice chmod fails under set -e.
#
# On every boot:
#   1. Write sqlconf.php from env vars (stateless container — it's lost on redeploy)
#   2. Wait for MySQL to accept connections
#   3. On first boot (< 10 tables): import the schema + create admin user
#   4. Start Apache directly (foreground)

set -eu

WEBROOT=/var/www/localhost/htdocs/openemr
SQLCONF="${WEBROOT}/sites/default/sqlconf.php"
DB_HOST="${MYSQL_HOST:-localhost}"
DB_PORT="${MYSQL_PORT:-3306}"
DB_USER="${MYSQL_USER:-openemr}"
DB_PASS="${MYSQL_PASS:-openemr}"
DB_NAME="${MYSQL_DATABASE:-openemr}"
OE_USER="${OE_USER:-admin}"
OE_PASS="${OE_PASS:-pass}"
MYSQL_WAIT_INTERVAL_SECONDS="${MYSQL_WAIT_INTERVAL_SECONDS:-3}"
MYSQL_MAX_WAIT_SECONDS="${MYSQL_MAX_WAIT_SECONDS:-600}"

resolve_bin() {
    for candidate in "$@"; do
        [ -n "$candidate" ] || continue
        if [ -x "$candidate" ]; then
            echo "$candidate"
            return 0
        fi
        if command -v "$candidate" >/dev/null 2>&1; then
            command -v "$candidate"
            return 0
        fi
    done
    return 1
}

PHP_BIN="$(resolve_bin php83 php)" || {
    echo "[copilot-start] ERROR: php binary not found in image." >&2
    exit 1
}

APACHE_BIN="$(resolve_bin /usr/sbin/httpd httpd /usr/sbin/apache2 apache2 /usr/sbin/apachectl apachectl)" || {
    echo "[copilot-start] ERROR: Apache binary not found in image." >&2
    exit 1
}

ensure_php_timezone_ini() {
    PHP_INI_EXTRA_DIR=""
    for candidate in /etc/php83/conf.d /usr/local/etc/php/conf.d /etc/php*/conf.d; do
        if [ -d "$candidate" ]; then
            PHP_INI_EXTRA_DIR="$candidate"
            break
        fi
    done

    if [ -z "$PHP_INI_EXTRA_DIR" ]; then
        echo "[copilot-start] PHP ini scan dir not found. Skipping timezone override."
        return 0
    fi

    echo "date.timezone = UTC" > "${PHP_INI_EXTRA_DIR}/00_openemr.ini"
}

ensure_apache_ssl_material() {
    CERT_DIR=/etc/ssl/certs
    KEY_DIR=/etc/ssl/private
    WEB_CERT="${CERT_DIR}/webserver.cert.pem"
    WEB_KEY="${KEY_DIR}/webserver.key.pem"
    SELF_CERT="${CERT_DIR}/selfsigned.cert.pem"
    SELF_KEY="${KEY_DIR}/selfsigned.key.pem"

    if [ -s "$WEB_CERT" ] && [ -s "$WEB_KEY" ]; then
        return 0
    fi

    OPENSSL_BIN="$(resolve_bin openssl)" || {
        echo "[copilot-start] ERROR: openssl not found; cannot generate Apache certificate." >&2
        exit 1
    }

    mkdir -p "$CERT_DIR" "$KEY_DIR"

    if ! [ -s "$SELF_CERT" ] || ! [ -s "$SELF_KEY" ]; then
        echo "[copilot-start] Generating self-signed Apache certificate..."
        "${OPENSSL_BIN}" req -x509 -newkey rsa:2048 -sha256 -nodes \
            -days 3650 \
            -subj "/C=US/ST=Illinois/L=Chicago/O=OpenEMR/OU=Railway/CN=localhost" \
            -keyout "$SELF_KEY" \
            -out "$SELF_CERT" >/dev/null 2>&1
    fi

    ln -sf "$SELF_CERT" "$WEB_CERT"
    ln -sf "$SELF_KEY" "$WEB_KEY"
}

patch_session_secure_flags() {
    echo "[copilot-start] Patching base-image session cookies for Railway HTTPS..."
    "${PHP_BIN}" -r "
        \$files = [
            '${WEBROOT}/src/Common/Session/SessionConfigurationBuilder.php' => static function (string \$content): string {
                if (strpos(\$content, \"'cookie_secure' => \\\$isSecure\") !== false) {
                    return \$content;
                }
                \$needle = \"// Set default values that are common across all session types\\n\";
                \$insert = \$needle
                    . \"        \\\$isSecure = (isset(\\\$_SERVER['HTTPS']) && \\\$_SERVER['HTTPS'] !== 'off')\\n\"
                    . \"            || (isset(\\\$_SERVER['HTTP_X_FORWARDED_PROTO']) && \\\$_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');\\n\\n\";
                if (strpos(\$content, \$needle) !== false) {
                    \$content = str_replace(\$needle, \$insert, \$content);
                }
                return str_replace(\"'cookie_secure' => false,\", \"'cookie_secure' => \\\$isSecure,\", \$content);
            },
            '${WEBROOT}/src/Common/Session/SessionUtil.php' => static function (string \$content): string {
                if (strpos(\$content, \"'secure' => \\\$isSecure,\") !== false) {
                    return \$content;
                }
                \$needle = \"    public static function setAppCookie(string \\\$appType): void\\n    {\\n\";
                \$insert = \$needle
                    . \"        \\\$isSecure = (isset(\\\$_SERVER['HTTPS']) && \\\$_SERVER['HTTPS'] !== 'off')\\n\"
                    . \"            || (isset(\\\$_SERVER['HTTP_X_FORWARDED_PROTO']) && \\\$_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');\\n\\n\";
                if (strpos(\$content, \$needle) !== false) {
                    \$content = str_replace(\$needle, \$insert, \$content);
                }
                return str_replace(\"'secure' => false,\", \"'secure' => \\\$isSecure,\", \$content);
            },
        ];

        foreach (\$files as \$path => \$patcher) {
            if (!file_exists(\$path)) {
                fwrite(STDERR, '[copilot-start] WARNING: session patch target missing: ' . \$path . PHP_EOL);
                continue;
            }
            \$original = file_get_contents(\$path);
            if (\$original === false) {
                fwrite(STDERR, '[copilot-start] WARNING: unable to read session patch target: ' . \$path . PHP_EOL);
                continue;
            }
            \$patched = \$patcher(\$original);
            if (\$patched !== \$original) {
                file_put_contents(\$path, \$patched);
            }
        }
        echo '[copilot-start] Session cookie patch applied.' . PHP_EOL;
    "
}

ensure_openemr_post_install() {
    echo "[copilot-start] Verifying OpenEMR post-install state..."
    "${PHP_BIN}" -r "
        require '${WEBROOT}/vendor/autoload.php';
        require '${WEBROOT}/library/classes/Installer.class.php';

        \$logger = new Psr\Log\NullLogger();
        \$installer = new Installer([
            'iuser' => '${OE_USER}',
            'iuserpass' => '${OE_PASS}',
            'iuname' => 'User',
            'iufname' => 'Admin',
            'igroup' => 'Default',
            'server' => '${DB_HOST}',
            'port' => '${DB_PORT}',
            'login' => '${DB_USER}',
            'pass' => '${DB_PASS}',
            'dbname' => '${DB_NAME}',
            'site' => 'default',
        ], \$logger);

        if (!\$installer->user_database_connection()) {
            fwrite(STDERR, '[copilot-start] Installer DB connection failed: ' . \$installer->error_message . PHP_EOL);
            exit(1);
        }

        \$queryValue = static function (mysqli \$db, string \$sql): string {
            \$result = \$db->query(\$sql);
            if (!\$result) {
                throw new RuntimeException('Query failed: ' . \$db->error);
            }
            \$row = \$result->fetch_row();
            \$result->free();
            return (string) (\$row[0] ?? '');
        };

        \$db = \$installer->dbh;
        \$globalsCount = (int) \$queryValue(\$db, 'SELECT COUNT(*) FROM globals');
        \$gaclGroupsCount = (int) \$queryValue(\$db, 'SELECT COUNT(*) FROM gacl_aro_groups');
        \$adminUsers = (int) \$queryValue(\$db, \"SELECT COUNT(*) FROM users WHERE username = '${OE_USER}'\");
        \$adminSecureUsers = (int) \$queryValue(\$db, \"SELECT COUNT(*) FROM users_secure WHERE username = '${OE_USER}'\");
        \$groupsCount = (int) \$queryValue(\$db, 'SELECT COUNT(*) FROM \`groups\`');
        \$oeSystemUsers = (int) \$queryValue(\$db, \"SELECT COUNT(*) FROM users WHERE username = 'oe-system'\");
        \$careCoordCount = (int) \$queryValue(\$db, 'SELECT COUNT(*) FROM module_acl_group_settings');

        if (!\$installer->add_version_info()) {
            fwrite(STDERR, '[copilot-start] add_version_info failed: ' . \$installer->error_message . PHP_EOL);
            exit(1);
        }

        if (\$globalsCount === 0) {
            if (!\$installer->insert_globals()) {
                fwrite(STDERR, '[copilot-start] insert_globals failed: ' . \$installer->error_message . PHP_EOL);
                exit(1);
            }
        }

        if (\$adminUsers === 0 || \$adminSecureUsers === 0) {
            if (!\$installer->add_initial_user()) {
                fwrite(STDERR, '[copilot-start] add_initial_user failed: ' . \$installer->error_message . PHP_EOL);
                exit(1);
            }
        } elseif (\$groupsCount === 0) {
            if (!\$db->query(\"INSERT INTO \`groups\` (id, name, user) VALUES (1, 'Default', '${OE_USER}')\")) {
                fwrite(STDERR, '[copilot-start] creating default group failed: ' . \$db->error . PHP_EOL);
                exit(1);
            }
        }

        if (\$gaclGroupsCount === 0) {
            if (!\$installer->install_gacl()) {
                fwrite(STDERR, '[copilot-start] install_gacl failed: ' . \$installer->error_message . PHP_EOL);
                exit(1);
            }
        }

        if (\$oeSystemUsers === 0) {
            if (!\$installer->install_additional_users()) {
                fwrite(STDERR, '[copilot-start] install_additional_users failed: ' . \$installer->error_message . PHP_EOL);
                exit(1);
            }
        }

        if (\$careCoordCount === 0) {
            if (!\$installer->on_care_coordination()) {
                fwrite(STDERR, '[copilot-start] on_care_coordination failed: ' . \$installer->error_message . PHP_EOL);
                exit(1);
            }
        }

        echo '[copilot-start] OpenEMR post-install verified.' . PHP_EOL;
    "
}

ensure_demo_patient() {
    echo "[copilot-start] Ensuring basic demo patient..."
    "${PHP_BIN}" -r "
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        \$db = new mysqli('${DB_HOST}', '${DB_USER}', '${DB_PASS}', '${DB_NAME}', (int) '${DB_PORT}');
        \$db->set_charset('utf8mb4');

        \$pidResult = \$db->query('SELECT COUNT(*) AS count FROM patient_data WHERE pid = 1');
        \$pidRow = \$pidResult->fetch_assoc();
        \$pidResult->free();
        \$hasDemoPid = (int) (\$pidRow['count'] ?? 0) > 0;

        if (\$hasDemoPid) {
            echo '[copilot-start] Basic demo patient seed skipped (pid=1 already present).' . PHP_EOL;
            exit(0);
        }

        \$uuid = trim((string) (\$db->query('SELECT UUID() AS uuid')->fetch_assoc()['uuid'] ?? ''));
        if (\$uuid === '') {
            fwrite(STDERR, '[copilot-start] Demo patient UUID generation failed.' . PHP_EOL);
            exit(1);
        }

        \$patientStmt = \$db->prepare(
            'INSERT INTO patient_data (pid, pubpid, uuid, fname, lname, DOB, sex, date, hipaa_allowemail, hipaa_allowsms)
             VALUES (1, ?, UUID_TO_BIN(?), ?, ?, ?, ?, NOW(), ?, ?)'
        );
        \$pubpid = 'DEMO-1';
        \$fname = 'Demo';
        \$lname = 'Patient';
        \$dob = '1980-01-01';
        \$sex = 'Female';
        \$allowEmail = 'NO';
        \$allowSms = 'NO';
        \$patientStmt->bind_param('ssssssss', \$pubpid, \$uuid, \$fname, \$lname, \$dob, \$sex, \$allowEmail, \$allowSms);
        \$patientStmt->execute();
        \$patientStmt->close();

        \$registryStmt = \$db->prepare(
            'INSERT INTO uuid_registry (uuid, table_name, table_id, table_vertical, couchdb, document_drive, mapped, created)
             VALUES (UUID_TO_BIN(?), ?, ?, ?, ?, 0, 0, NOW())'
        );
        \$tableName = 'patient_data';
        \$tableId = '1';
        \$tableVertical = '';
        \$couchdb = '';
        \$registryStmt->bind_param('sssss', \$uuid, \$tableName, \$tableId, \$tableVertical, \$couchdb);
        \$registryStmt->execute();
        \$registryStmt->close();

        echo '[copilot-start] Basic demo patient created (pid=1, pubpid=DEMO-1).' . PHP_EOL;
    "
}

ensure_extended_demo_data() {
    echo "[copilot-start] Seeding golden patients (Jane Doe & John Doe)..."
    "${PHP_BIN}" -r "
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        \$db = new mysqli('${DB_HOST}', '${DB_USER}', '${DB_PASS}', '${DB_NAME}', (int) '${DB_PORT}');
        \$db->set_charset('utf8mb4');

        // Clean up any stale data from previous broken boots.
        \$db->query(\"DELETE FROM lists WHERE pid = 0 AND user = 'admin'\");
        \$db->query('DELETE FROM form_soap WHERE pid = 0');
        \$db->query('DELETE FROM form_vitals WHERE pid = 0');
        \$db->query('DELETE FROM forms WHERE pid = 0');
        \$db->query(\"DELETE FROM patient_data WHERE pid = 0\");
        \$db->query(\"DELETE FROM gacl_aro WHERE id = 0\");

        // ========== Helper Functions ==========

        \$addPatient = function(\$fname, \$lname, \$dob, \$sex, \$pubpid, \$street, \$city, \$state, \$zip) use (\$db) {
            \$check = \$db->query(\"SELECT pid FROM patient_data WHERE pubpid='\$pubpid' AND pid > 0\");
            if (\$check->num_rows > 0) return (int) \$check->fetch_row()[0];

            \$maxRes = \$db->query('SELECT COALESCE(MAX(pid), 1) + 1 FROM patient_data WHERE pid > 0');
            \$newPid = (int) \$maxRes->fetch_row()[0];
            \$uuidRes = \$db->query('SELECT UUID()');
            \$uuid = \$uuidRes->fetch_row()[0];

            \$stmt = \$db->prepare('INSERT INTO patient_data (pid, fname, lname, DOB, sex, pubpid, uuid, date, street, city, state, postal_code, hipaa_allowemail, hipaa_allowsms) VALUES (?, ?, ?, ?, ?, ?, UUID_TO_BIN(?), NOW(), ?, ?, ?, ?, \"NO\", \"NO\")');
            \$stmt->bind_param('issssssssss', \$newPid, \$fname, \$lname, \$dob, \$sex, \$pubpid, \$uuid, \$street, \$city, \$state, \$zip);
            \$stmt->execute();
            \$stmt->close();

            \$db->query(\"INSERT IGNORE INTO uuid_registry (uuid, table_name, table_id, created) VALUES (UUID_TO_BIN('\$uuid'), 'patient_data', '\$newPid', NOW())\");
            return \$newPid;
        };

        \$addEncounter = function(\$pid, \$date, \$reason) use (\$db) {
            \$db->query(\"INSERT INTO form_encounter (date, reason, pid, provider_id, facility_id, pc_catid) VALUES ('\$date', '\$reason', \$pid, 1, 1, 5)\");
            \$encounterId = \$db->insert_id;
            \$db->query(\"INSERT INTO forms (date, encounter, form_name, form_id, pid, user, authorized) VALUES ('\$date', \$encounterId, 'New Patient Encounter', \$encounterId, \$pid, 'admin', 1)\");
            return \$encounterId;
        };

        \$addSoap = function(\$pid, \$encounterId, \$date, \$s, \$o, \$a, \$p) use (\$db) {
            \$stmt = \$db->prepare(\"SELECT id FROM form_soap WHERE pid = ? AND assessment = ?\");
            \$stmt->bind_param('is', \$pid, \$a);
            \$stmt->execute();
            if (\$stmt->get_result()->num_rows > 0) { \$stmt->close(); return; }
            \$stmt->close();

            \$db->query(\"INSERT INTO forms (date, encounter, form_name, form_id, pid, user, authorized) VALUES ('\$date', \$encounterId, 'SOAP', 0, \$pid, 'admin', 1)\");
            \$formId = \$db->insert_id;
            \$db->query(\"UPDATE forms SET form_id = \$formId WHERE id = \$formId\");
            \$stmt = \$db->prepare('INSERT INTO form_soap (id, date, pid, subjective, objective, assessment, plan) VALUES (?, ?, ?, ?, ?, ?, ?)');
            \$stmt->bind_param('issssss', \$formId, \$date, \$pid, \$s, \$o, \$a, \$p);
            \$stmt->execute();
            \$stmt->close();
        };

        \$addVitals = function(\$pid, \$encounterId, \$date, \$bps, \$bpd, \$pulse, \$weight, \$height, \$bmi) use (\$db) {
            \$check = \$db->query(\"SELECT id FROM form_vitals WHERE pid = \$pid AND date = '\$date'\");
            if (\$check->num_rows > 0) return;

            \$db->query(\"INSERT INTO forms (date, encounter, form_name, form_id, pid, user, authorized) VALUES ('\$date', \$encounterId, 'Vitals', 0, \$pid, 'admin', 1)\");
            \$formId = \$db->insert_id;
            \$db->query(\"UPDATE forms SET form_id = \$formId WHERE id = \$formId\");
            \$stmt = \$db->prepare('INSERT INTO form_vitals (id, date, pid, bps, bpd, pulse, weight, height, BMI) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            \$stmt->bind_param('isissiids', \$formId, \$date, \$pid, \$bps, \$bpd, \$pulse, \$weight, \$height, \$bmi);
            \$stmt->execute();
            \$stmt->close();
        };

        \$addAllergy = function(\$pid, \$title, \$reaction, \$severity, \$begdate = null) use (\$db) {
            \$stmt = \$db->prepare('SELECT id FROM lists WHERE pid = ? AND title = ? AND type = \"allergy\"');
            \$stmt->bind_param('is', \$pid, \$title);
            \$stmt->execute();
            if (\$stmt->get_result()->num_rows > 0) { \$stmt->close(); return; }
            \$stmt->close();

            \$stmt = \$db->prepare('INSERT INTO lists (type, title, begdate, pid, user, activity, reaction, severity_al) VALUES (\"allergy\", ?, ?, ?, \"admin\", 1, ?, ?)');
            \$stmt->bind_param('ssiss', \$title, \$begdate, \$pid, \$reaction, \$severity);
            \$stmt->execute();
            \$stmt->close();
        };

        \$addMedicalProblem = function(\$pid, \$title, \$diagnosis, \$begdate) use (\$db) {
            \$stmt = \$db->prepare('SELECT id FROM lists WHERE pid = ? AND diagnosis = ? AND type = \"medical_problem\"');
            \$stmt->bind_param('is', \$pid, \$diagnosis);
            \$stmt->execute();
            if (\$stmt->get_result()->num_rows > 0) { \$stmt->close(); return; }
            \$stmt->close();

            \$stmt = \$db->prepare('INSERT INTO lists (type, title, diagnosis, begdate, pid, user, activity) VALUES (\"medical_problem\", ?, ?, ?, ?, \"admin\", 1)');
            \$stmt->bind_param('sssi', \$title, \$diagnosis, \$begdate, \$pid);
            \$stmt->execute();
            \$stmt->close();
        };

        \$addMedication = function(\$pid, \$drug, \$dosage, \$frequency, \$route = 'Oral') use (\$db) {
            \$stmt = \$db->prepare('SELECT id FROM prescriptions WHERE patient_id = ? AND drug = ?');
            \$stmt->bind_param('is', \$pid, \$drug);
            \$stmt->execute();
            \$hasPrescription = \$stmt->get_result()->num_rows > 0;
            \$stmt->close();

            if (!\$hasPrescription) {
                \$stmt = \$db->prepare('INSERT INTO prescriptions (patient_id, drug, dosage, form, route, \`interval\`, start_date, txDate, usage_category_title, request_intent_title, active) VALUES (?, ?, ?, 0, ?, 0, CURDATE(), CURDATE(), \"\", \"\", 1)');
                \$stmt->bind_param('isss', \$pid, \$drug, \$dosage, \$route);
                \$stmt->execute();
                \$stmt->close();
            }

            // Keep lists.type=medication in sync so EvidenceAssembler and chart UI
            // have one canonical medication source of truth.
            \$stmt = \$db->prepare('SELECT id FROM lists WHERE pid = ? AND title = ? AND type = \"medication\"');
            \$stmt->bind_param('is', \$pid, \$drug);
            \$stmt->execute();
            \$hasListMedication = \$stmt->get_result()->num_rows > 0;
            \$stmt->close();

            if (!\$hasListMedication) {
                \$stmt = \$db->prepare('INSERT INTO lists (type, title, begdate, pid, user, activity) VALUES (\"medication\", ?, CURDATE(), ?, \"admin\", 1)');
                \$stmt->bind_param('si', \$drug, \$pid);
                \$stmt->execute();
                \$stmt->close();
            }
        };

        \$addInsurance = function(\$pid, \$type, \$provider, \$planName, \$policyNumber, \$groupNumber) use (\$db) {
            \$stmt = \$db->prepare('SELECT id FROM insurance_data WHERE pid = ? AND type = ?');
            \$stmt->bind_param('is', \$pid, \$type);
            \$stmt->execute();
            if (\$stmt->get_result()->num_rows > 0) { \$stmt->close(); return; }
            \$stmt->close();

            \$stmt = \$db->prepare('INSERT INTO insurance_data (pid, type, provider, plan_name, policy_number, group_number, date) VALUES (?, ?, ?, ?, ?, ?, CURDATE())');
            \$stmt->bind_param('isssss', \$pid, \$type, \$provider, \$planName, \$policyNumber, \$groupNumber);
            \$stmt->execute();
            \$stmt->close();
        };

        \$addLabOrder = function(\$pid, \$encounterId, \$date, \$orderType, \$results) use (\$db) {
            try {
                \$orderTypeColumn = 'procedure_order_type';
                \$legacyOrderTypeRes = \$db->query(\"SHOW COLUMNS FROM procedure_order LIKE 'order_type'\");
                if (\$legacyOrderTypeRes && \$legacyOrderTypeRes->num_rows > 0) {
                    \$orderTypeColumn = 'order_type';
                }

                // Create procedure_order
                \$stmt = \$db->prepare(\"INSERT INTO procedure_order (patient_id, encounter_id, provider_id, date_ordered, \$orderTypeColumn, date_collected, order_status) VALUES (?, ?, 1, ?, ?, ?, 'complete')\");
                \$stmt->bind_param('iisss', \$pid, \$encounterId, \$date, \$orderType, \$date);
                \$stmt->execute();
                \$orderId = \$db->insert_id;
                \$stmt->close();

                // Link the order to displayable lab procedure metadata.
                \$stmt = \$db->prepare('INSERT INTO procedure_order_code (procedure_order_id, procedure_order_seq, procedure_code, procedure_name, procedure_source) VALUES (?, 1, ?, ?, \"1\")');
                \$procedureCode = isset(\$results[0]['code']) ? (string) \$results[0]['code'] : 'LAB';
                \$procedureName = isset(\$results[0]['text']) ? (string) \$results[0]['text'] : 'Laboratory Panel';
                \$stmt->bind_param('iss', \$orderId, \$procedureCode, \$procedureName);
                \$stmt->execute();
                \$stmt->close();

                // Create procedure_report
                \$stmt = \$db->prepare('INSERT INTO procedure_report (procedure_order_id, date_collected, date_report, report_status) VALUES (?, ?, ?, \"final\")');
                \$stmt->bind_param('iss', \$orderId, \$date, \$date);
                \$stmt->execute();
                \$reportId = \$db->insert_id;
                \$stmt->close();

                // Create procedure_results for each result
                foreach (\$results as \$r) {
                    \$stmt = \$db->prepare('INSERT INTO procedure_result (procedure_report_id, result_code, result_text, result, units, \`range\`, abnormal, result_status) VALUES (?, ?, ?, ?, ?, ?, ?, \"final\")');
                    \$stmt->bind_param('issssss', \$reportId, \$r['code'], \$r['text'], \$r['value'], \$r['units'], \$r['range'], \$r['abnormal']);
                    \$stmt->execute();
                    \$stmt->close();
                }
            } catch (Throwable \$e) {
                fwrite(STDERR, '[copilot-start] Lab seed skipped: ' . \$e->getMessage() . PHP_EOL);
            }
        };

        \$addMessage = function(\$pid, \$date, \$title, \$body, \$assignedTo = 'admin') use (\$db) {
            \$stmt = \$db->prepare('SELECT id FROM pnotes WHERE pid = ? AND title = ? AND body = ?');
            \$stmt->bind_param('iss', \$pid, \$title, \$body);
            \$stmt->execute();
            if (\$stmt->get_result()->num_rows > 0) { \$stmt->close(); return; }
            \$stmt->close();

            \$stmt = \$db->prepare('INSERT INTO pnotes (date, body, pid, user, groupname, activity, authorized, title, assigned_to, message_status) VALUES (?, ?, ?, \"admin\", \"Default\", 1, 1, ?, ?, \"New\")');
            \$stmt->bind_param('ssiss', \$date, \$body, \$pid, \$title, \$assignedTo);
            \$stmt->execute();
            \$stmt->close();
        };

        \$addPatientReminder = function(\$pid, \$dateCreated, \$dueStatus, \$category, \$item) use (\$db) {
            \$stmt = \$db->prepare('SELECT id FROM patient_reminders WHERE pid = ? AND category = ? AND item = ? AND due_status = ?');
            \$stmt->bind_param('isss', \$pid, \$category, \$item, \$dueStatus);
            \$stmt->execute();
            if (\$stmt->get_result()->num_rows > 0) { \$stmt->close(); return; }
            \$stmt->close();

            \$stmt = \$db->prepare('INSERT INTO patient_reminders (active, due_status, pid, category, item, date_created, date_sent, email_status, mail_status, sms_status, voice_status) VALUES (1, ?, ?, ?, ?, ?, ?, 1, 0, 0, 0)');
            \$stmt->bind_param('sissss', \$dueStatus, \$pid, \$category, \$item, \$dateCreated, \$dateCreated);
            \$stmt->execute();
            \$stmt->close();
        };

        \$addDisclosure = function(\$pid, \$date, \$event, \$recipient, \$description) use (\$db) {
            \$stmt = \$db->prepare('SELECT id FROM extended_log WHERE patient_id = ? AND event = ? AND recipient = ? AND description = ?');
            \$stmt->bind_param('isss', \$pid, \$event, \$recipient, \$description);
            \$stmt->execute();
            if (\$stmt->get_result()->num_rows > 0) { \$stmt->close(); return; }
            \$stmt->close();

            \$stmt = \$db->prepare('INSERT INTO extended_log (date, event, user, recipient, description, patient_id) VALUES (?, ?, \"admin\", ?, ?, ?)');
            \$stmt->bind_param('ssssi', \$date, \$event, \$recipient, \$description, \$pid);
            \$stmt->execute();
            \$stmt->close();
        };

        \$addAmendment = function(\$pid, \$date, \$from, \$status, \$desc, \$note) use (\$db) {
            \$stmt = \$db->prepare('SELECT amendment_id FROM amendments WHERE pid = ? AND amendment_desc = ?');
            \$stmt->bind_param('is', \$pid, \$desc);
            \$stmt->execute();
            \$existing = \$stmt->get_result()->fetch_assoc();
            \$stmt->close();
            if (\$existing && isset(\$existing['amendment_id'])) {
                return (int) \$existing['amendment_id'];
            }

            \$createdBy = 1;
            \$stmt = \$db->prepare('INSERT INTO amendments (amendment_date, amendment_by, amendment_status, pid, amendment_desc, created_by, created_time) VALUES (?, ?, ?, ?, ?, ?, ?)');
            \$stmt->bind_param('sssisis', \$date, \$from, \$status, \$pid, \$desc, \$createdBy, \$date);
            \$stmt->execute();
            \$amendmentId = \$db->insert_id;
            \$stmt->close();

            \$stmt = \$db->prepare('INSERT INTO amendments_history (amendment_id, amendment_note, amendment_status, created_by, created_time) VALUES (?, ?, ?, ?, ?)');
            \$stmt->bind_param('issis', \$amendmentId, \$note, \$status, \$createdBy, \$date);
            \$stmt->execute();
            \$stmt->close();
            return (int) \$amendmentId;
        };

        // Keep only golden patients (Jane/John) AND Synthea-derived demo patients.
        // Synthea patients use the 'SYN-' pubpid prefix; their seed runs separately
        // via ensure_synthea_demo_data and must survive this purge.
        \$goldenPubpids = ['JANE-001', 'JOHN-001', 'MARIA-001', 'SARAH-001', 'DAVID-001', 'PATRICIA-001', 'JENNIFER-001', 'ROBERT-001', 'MICHAEL-001', 'JAMES-001'];
        \$goldenCsv = \"'\" . implode(\"','\", \$goldenPubpids) . \"'\";
        \$purgeRows = \$db->query(\"SELECT pid FROM patient_data WHERE pubpid NOT IN (\$goldenCsv) AND pubpid NOT LIKE 'SYN-%'\");
        \$purgePids = [];
        while (\$row = \$purgeRows->fetch_assoc()) {
            \$purgePids[] = (int) (\$row['pid'] ?? 0);
        }
        \$execIgnore = function(string \$sql) use (\$db): void {
            try {
                \$db->query(\$sql);
            } catch (Throwable) {
                // Optional table/module not present on this instance.
            }
        };

        if (\$purgePids !== []) {
            \$purgePidSql = implode(',', array_map('intval', \$purgePids));

            \$db->query(\"DELETE FROM procedure_result WHERE procedure_report_id IN (
                SELECT prp.procedure_report_id
                FROM procedure_report prp
                JOIN procedure_order po ON po.procedure_order_id = prp.procedure_order_id
                WHERE po.patient_id IN (\$purgePidSql)
            )\");
            \$db->query(\"DELETE FROM procedure_order_code WHERE procedure_order_id IN (
                SELECT procedure_order_id FROM procedure_order WHERE patient_id IN (\$purgePidSql)
            )\");
            \$db->query(\"DELETE FROM procedure_report WHERE procedure_order_id IN (
                SELECT procedure_order_id FROM procedure_order WHERE patient_id IN (\$purgePidSql)
            )\");
            \$db->query(\"DELETE FROM procedure_order WHERE patient_id IN (\$purgePidSql)\");
            \$db->query(\"DELETE FROM forms WHERE pid IN (\$purgePidSql)\");
            \$db->query(\"DELETE FROM form_soap WHERE pid IN (\$purgePidSql)\");
            \$db->query(\"DELETE FROM form_vitals WHERE pid IN (\$purgePidSql)\");
            \$db->query(\"DELETE FROM form_encounter WHERE pid IN (\$purgePidSql)\");
            \$db->query(\"DELETE FROM lists WHERE pid IN (\$purgePidSql)\");
            \$db->query(\"DELETE FROM prescriptions WHERE patient_id IN (\$purgePidSql)\");
            \$db->query(\"DELETE FROM insurance_data WHERE pid IN (\$purgePidSql)\");
            \$db->query(\"DELETE FROM patient_data WHERE pid IN (\$purgePidSql)\");

            // Best-effort cleanup for optional tables (depends on installed modules/schema version).
            \$execIgnore(\"DELETE FROM pnotes WHERE pid IN (\$purgePidSql)\");
            \$execIgnore(\"DELETE FROM patient_reminders WHERE pid IN (\$purgePidSql)\");
            \$execIgnore(\"DELETE FROM amendments_history WHERE amendment_id IN (
                SELECT amendment_id FROM amendments WHERE pid IN (\$purgePidSql)
            )\");
            \$execIgnore(\"DELETE FROM amendments WHERE pid IN (\$purgePidSql)\");
            \$execIgnore(\"DELETE FROM medex_recalls WHERE r_pid IN (\$purgePidSql)\");
            \$execIgnore(\"DELETE FROM openemr_postcalendar_events WHERE pc_pid IN (\$purgePidSql)\");
            \$execIgnore(\"DELETE FROM extended_log WHERE patient_id IN (\$purgePidSql)\");
        }

        // ========== JANE DOE - Complex Patient ==========
        \$jane = \$addPatient('Jane', 'Doe', '1958-03-15', 'Female', 'JANE-001', '456 Maple Ave', 'Chicago', 'IL', '60601');

        // Jane's Allergies
        \$addAllergy(\$jane, 'Penicillin', 'Anaphylaxis', 'severe');
        \$addAllergy(\$jane, 'Sulfa drugs', 'Rash', 'moderate');

        // Jane's Medical Problems (ICD-10 codes)
        \$addMedicalProblem(\$jane, 'Type 2 DM with hyperglycemia', 'ICD10:E11.65', '2015-06-01');
        \$addMedicalProblem(\$jane, 'Essential hypertension', 'ICD10:I10', '2012-03-15');
        \$addMedicalProblem(\$jane, 'CKD Stage 3', 'ICD10:N18.3', '2020-01-10');
        \$addMedicalProblem(\$jane, 'Hyperlipidemia', 'ICD10:E78.0', '2018-09-20');

        // Jane's Medications
        \$addMedication(\$jane, 'Metformin', '1000mg', 'BID');
        \$addMedication(\$jane, 'Lisinopril', '20mg', 'Daily');
        \$addMedication(\$jane, 'Atorvastatin', '40mg', 'Daily');
        \$addMedication(\$jane, 'Amlodipine', '5mg', 'Daily');

        // Jane's Insurance
        \$addInsurance(\$jane, 'primary', 'Blue Cross Blue Shield', 'PPO Gold', 'BCBS-12345678', 'GRP-001');
        \$addInsurance(\$jane, 'secondary', 'Medicare', 'Part B', 'MED-9876543', '');

        // Jane's Encounter 1 - Diabetes Followup
        \$janeEnc1 = \$addEncounter(\$jane, '2025-12-10', 'Diabetes Followup');
        \$addVitals(\$jane, \$janeEnc1, '2025-12-10', '142', '88', 78, 185, 64, 31.8);
        \$addSoap(\$jane, \$janeEnc1, '2025-12-10',
            'Patient presents for routine diabetes and hypertension management. Reports occasional dizziness when standing quickly. Compliant with medications but admits to dietary indiscretion during holidays. Denies chest pain, shortness of breath, or lower extremity swelling.',
            'BP 142/88, HR 78, Weight 185 lbs, BMI 31.8. Alert and oriented. Heart regular rate and rhythm, no murmurs. Lungs clear. Extremities without edema. Monofilament exam intact bilaterally. No foot ulcers noted.',
            'Type 2 diabetes mellitus with suboptimal control (HbA1c 7.8%). Essential hypertension, slightly elevated. CKD Stage 3 stable. Hyperlipidemia on statin therapy.',
            'Continue current medications. Reinforce dietary counseling and carb counting. Repeat HbA1c in 3 months. Consider nephrology referral if eGFR continues to decline. RTC in 3 months.'
        );

        // Jane's Labs for Encounter 1
        \$addLabOrder(\$jane, \$janeEnc1, '2025-12-10', 'laboratory_test', [
            ['code' => '4548-4', 'text' => 'Hemoglobin A1c', 'value' => '7.8', 'units' => '%', 'range' => '4.0-5.6', 'abnormal' => 'high'],
            ['code' => '2160-0', 'text' => 'Creatinine', 'value' => '1.4', 'units' => 'mg/dL', 'range' => '0.7-1.2', 'abnormal' => 'high'],
            ['code' => '33914-3', 'text' => 'eGFR', 'value' => '52', 'units' => 'mL/min/1.73m2', 'range' => '>60', 'abnormal' => 'low'],
            ['code' => '2093-3', 'text' => 'Total Cholesterol', 'value' => '198', 'units' => 'mg/dL', 'range' => '<200', 'abnormal' => ''],
            ['code' => '2089-1', 'text' => 'LDL Cholesterol', 'value' => '110', 'units' => 'mg/dL', 'range' => '<100', 'abnormal' => 'high'],
        ]);

        \$addMessage(
            \$jane,
            '2026-02-14 09:20:00',
            'Lab Results',
            'Please review elevated A1c and mild kidney function decline before next follow-up.',
            'physician'
        );
        \$addMessage(
            \$jane,
            '2026-02-16 08:05:00',
            'Patient Reminders',
            'Patient requested nutrition handout and nephrology referral update.',
            'nurse'
        );
        \$addPatientReminder(\$jane, '2026-02-16 08:10:00', 'due', 'clinical_reminder_widget', 'rule_dm_hemo_a1c');
        \$addPatientReminder(\$jane, '2026-02-16 08:12:00', 'soon_due', 'clinical_reminder_widget', 'rule_dm_eye');
        \$addDisclosure(
            \$jane,
            '2026-02-10 15:30:00',
            'disclosure-treatment',
            'Northside Nephrology Associates',
            'Shared latest CMP and medication list per referral request.'
        );
        \$addAmendment(
            \$jane,
            '2026-02-12 11:00:00',
            'patient',
            'approved',
            'Correct family history entry to include maternal CKD diagnosis.',
            'Amendment reviewed and chart updated after patient call.'
        );

        // Jane's Encounter 2 - Urgent Visit
        \$janeEnc2 = \$addEncounter(\$jane, '2026-02-15', 'Urgent Visit - Elevated Blood Pressure');
        \$addSoap(\$jane, \$janeEnc2, '2026-02-15',
            'Patient called in with home BP readings consistently 150-160/95-100 over past week. Reports mild headache but no visual changes, chest pain, or neurological symptoms. Has been taking all medications as prescribed.',
            'BP in office 158/96, repeat 152/92 after 5 min rest. HR 82. Alert, no acute distress. Fundoscopic exam shows mild arteriolar narrowing, no hemorrhages or papilledema.',
            'Hypertensive urgency in setting of CKD. Blood pressure above goal despite current regimen. Need to optimize antihypertensive therapy while being mindful of renal function.',
            'Increase Amlodipine from 5mg to 10mg daily. Continue Lisinopril at current dose given CKD. Home BP monitoring twice daily. Low sodium diet reinforced. Urgent lab recheck of renal function. Return in 1 week for BP recheck.'
        );

        // ========== JOHN DOE - Simple/Healthy Patient ==========
        \$john = \$addPatient('John', 'Doe', '1995-07-22', 'Male', 'JOHN-001', '789 Pine St', 'Chicago', 'IL', '60602');

        // John has NO allergies documented (clean history)

        // John has NO medical problems (healthy)

        // John has NO medications

        // John's Insurance
        \$addInsurance(\$john, 'primary', 'Aetna', 'HMO Standard', 'AET-55556666', 'GRP-002');

        // John's Encounter - Annual Physical
        \$johnEnc1 = \$addEncounter(\$john, '2026-01-20', 'Annual Physical Exam');
        \$addVitals(\$john, \$johnEnc1, '2026-01-20', '118', '76', 68, 175, 70, 25.1);
        \$addSoap(\$john, \$johnEnc1, '2026-01-20',
            'Healthy 30-year-old male presenting for annual wellness exam. No current complaints. Exercises regularly (runs 3x/week). Non-smoker, occasional social alcohol. No significant family history of heart disease or diabetes. Up to date on vaccinations.',
            'BP 118/76, HR 68, Weight 175 lbs, Height 70 in, BMI 25.1. Well-appearing, athletic build. HEENT normal. Heart regular rate and rhythm, no murmurs. Lungs clear. Abdomen soft, non-tender. Extremities normal.',
            'Healthy adult male. All vitals within normal limits. No acute or chronic medical issues identified.',
            'Continue healthy lifestyle. Return annually for wellness exam. Age-appropriate health maintenance discussed.'
        );

        // John's Labs - Basic Metabolic Panel (all normal)
        \$addLabOrder(\$john, \$johnEnc1, '2026-01-20', 'laboratory_test', [
            ['code' => '2160-0', 'text' => 'Creatinine', 'value' => '0.9', 'units' => 'mg/dL', 'range' => '0.7-1.2', 'abnormal' => ''],
            ['code' => '2345-7', 'text' => 'Glucose', 'value' => '92', 'units' => 'mg/dL', 'range' => '70-100', 'abnormal' => ''],
            ['code' => '6299-2', 'text' => 'BUN', 'value' => '14', 'units' => 'mg/dL', 'range' => '7-20', 'abnormal' => ''],
            ['code' => '2951-2', 'text' => 'Sodium', 'value' => '140', 'units' => 'mEq/L', 'range' => '136-145', 'abnormal' => ''],
            ['code' => '2823-3', 'text' => 'Potassium', 'value' => '4.2', 'units' => 'mEq/L', 'range' => '3.5-5.0', 'abnormal' => ''],
        ]);
        \$addMessage(
            \$john,
            '2026-01-22 10:45:00',
            'Chart Note',
            'Annual wellness follow-up sent with lifestyle reinforcement and normal lab summary.',
            'admin'
        );
        \$addPatientReminder(\$john, '2026-01-22 10:50:00', 'not_due', 'clinical_reminder_widget', 'rule_cs_colon');
        \$addDisclosure(
            \$john,
            '2026-01-25 13:15:00',
            'disclosure-payment',
            'Aetna Claims Processing',
            'Released annual preventive billing summary for claims reconciliation.'
        );
        \$addAmendment(
            \$john,
            '2026-01-28 09:00:00',
            'insurance',
            'rejected',
            'Requested change to policy identifier formatting.',
            'Rejected because payer confirmed the original identifier is correct.'
        );

        // ========== MARIA GARCIA - Asthma + GERD + HTN, NSAID allergy ==========
        \$maria = \$addPatient('Maria', 'Garcia', '1979-06-14', 'Female', 'MARIA-001', '101 Oak Blvd', 'Houston', 'TX', '77001');
        \$addAllergy(\$maria, 'Ibuprofen', 'Urticaria', 'moderate');
        \$addAllergy(\$maria, 'Aspirin', 'Bronchospasm', 'severe');
        \$addMedicalProblem(\$maria, 'Asthma', 'ICD10:J45.40', '2005-03-01');
        \$addMedicalProblem(\$maria, 'Gastroesophageal reflux disease', 'ICD10:K21.0', '2018-07-20');
        \$addMedicalProblem(\$maria, 'Essential hypertension', 'ICD10:I10', '2021-02-10');
        \$addMedication(\$maria, 'Albuterol inhaler', '90mcg', 'PRN');
        \$addMedication(\$maria, 'Omeprazole', '20mg', 'Daily');
        \$addMedication(\$maria, 'Metoprolol succinate', '25mg', 'Daily');
        \$addInsurance(\$maria, 'primary', 'United HealthCare', 'Select HMO', 'UHC-33445566', 'GRP-003');
        \$mariaEnc1 = \$addEncounter(\$maria, '2025-11-05', 'Asthma Follow-up');
        \$addVitals(\$maria, \$mariaEnc1, '2025-11-05', '135', '85', 80, 155, 63, 27.4);
        \$addSoap(\$maria, \$mariaEnc1, '2025-11-05',
            'Patient reports 3-4 rescue inhaler uses per week, particularly in the morning. Heartburn well controlled on omeprazole. Blood pressure trending high on last two home readings.',
            'BP 135/85, HR 80, Weight 155 lbs. Mild expiratory wheeze on auscultation. Lungs otherwise clear. No accessory muscle use. Abdomen soft, no epigastric tenderness.',
            'Persistent moderate asthma, partially controlled. GERD stable on current therapy. Stage 1 hypertension, borderline.',
            'Step up asthma therapy: add inhaled corticosteroid (Fluticasone 110mcg BID). Continue omeprazole. Increase metoprolol to 50mg if next BP reading elevated. Return in 6 weeks.'
        );
        \$addLabOrder(\$maria, \$mariaEnc1, '2025-11-05', 'laboratory_test', [
            ['code' => '2093-3', 'text' => 'Total Cholesterol', 'value' => '215', 'units' => 'mg/dL', 'range' => '<200', 'abnormal' => 'high'],
            ['code' => '2085-9', 'text' => 'HDL Cholesterol', 'value' => '52', 'units' => 'mg/dL', 'range' => '>40', 'abnormal' => ''],
        ]);

        // ========== ROBERT CHEN - Post-MI + Afib + CKD, ACE-inhibitor allergy ==========
        \$robert = \$addPatient('Robert', 'Chen', '1952-11-28', 'Male', 'ROBERT-001', '222 Elm Street', 'San Francisco', 'CA', '94102');
        \$addAllergy(\$robert, 'Lisinopril', 'Angioedema', 'severe');
        \$addMedicalProblem(\$robert, 'Old myocardial infarction', 'ICD10:I25.2', '2020-08-15');
        \$addMedicalProblem(\$robert, 'Atrial fibrillation, persistent', 'ICD10:I48.11', '2022-01-20');
        \$addMedicalProblem(\$robert, 'CKD Stage 2', 'ICD10:N18.2', '2023-05-10');
        \$addMedication(\$robert, 'Warfarin', '5mg', 'Daily');
        \$addMedication(\$robert, 'Diltiazem', '120mg', 'Daily');
        \$addMedication(\$robert, 'Rosuvastatin', '20mg', 'Daily');
        \$addInsurance(\$robert, 'primary', 'Medicare', 'Part A/B', 'MED-1122334', '');
        \$robertEnc1 = \$addEncounter(\$robert, '2026-01-08', 'Cardiology Follow-up');
        \$addVitals(\$robert, \$robertEnc1, '2026-01-08', '128', '80', 72, 168, 67, 26.3);
        \$addSoap(\$robert, \$robertEnc1, '2026-01-08',
            'Patient presents for post-MI and atrial fibrillation follow-up. Reports mild fatigue on exertion. INR checked last week was 2.1. No bleeding episodes. No chest pain at rest.',
            'BP 128/80, HR 72 irregularly irregular. Mild S3 gallop. No JVD. Lungs clear. No peripheral edema. Creatinine stable at 1.3.',
            'Afib rate-controlled. INR therapeutic. Post-MI on secondary prevention. CKD Stage 2 stable. ACE inhibitor contraindicated given prior angioedema.',
            'Continue warfarin targeting INR 2-3. Continue diltiazem for rate control. Avoid ACE inhibitors. Echo in 6 months. INR recheck in 2 weeks.'
        );
        \$addLabOrder(\$robert, \$robertEnc1, '2026-01-08', 'laboratory_test', [
            ['code' => '5902-2', 'text' => 'PT/INR', 'value' => '2.1', 'units' => 'ratio', 'range' => '2.0-3.0', 'abnormal' => ''],
            ['code' => '2160-0', 'text' => 'Creatinine', 'value' => '1.3', 'units' => 'mg/dL', 'range' => '0.7-1.2', 'abnormal' => 'high'],
        ]);

        // ========== SARAH WILLIAMS - Gestational DM + Pregnancy ==========
        \$sarah = \$addPatient('Sarah', 'Williams', '1990-09-03', 'Female', 'SARAH-001', '333 Cherry Lane', 'Denver', 'CO', '80201');
        \$addAllergy(\$sarah, 'Trimethoprim-sulfamethoxazole', 'Rash', 'mild');
        \$addMedicalProblem(\$sarah, 'Gestational diabetes mellitus', 'ICD10:O24.419', '2026-01-15');
        \$addMedicalProblem(\$sarah, 'Pregnancy, third trimester', 'ICD10:Z34.32', '2025-07-01');
        \$addMedication(\$sarah, 'Insulin glargine', '20 units', 'Nightly');
        \$addMedication(\$sarah, 'Prenatal vitamins', '1 tablet', 'Daily');
        \$addInsurance(\$sarah, 'primary', 'Cigna', 'PPO Standard', 'CIG-77889900', 'GRP-004');
        \$sarahEnc1 = \$addEncounter(\$sarah, '2026-02-20', 'Obstetrics Visit - 34 Weeks');
        \$addVitals(\$sarah, \$sarahEnc1, '2026-02-20', '122', '78', 82, 178, 65, 29.7);
        \$addSoap(\$sarah, \$sarahEnc1, '2026-02-20',
            'Sarah presents at 34 weeks gestation with gestational diabetes. Fasting glucose running 95-105, post-meal 130-145 on current insulin dose. Fetal movement normal. No contractions.',
            'BP 122/78, HR 82. Fundal height 34 cm. Fetal heart tones 148 bpm. Mild pedal edema. No proteinuria on dipstick.',
            'Gestational diabetes mellitus, glucose partially controlled on insulin. Third trimester pregnancy. Mild physiologic edema.',
            'Increase insulin glargine to 24 units nightly. Continue fasting and post-meal glucose log. NST twice weekly starting at 36 weeks. Delivery planning discussion at next visit.'
        );
        \$addLabOrder(\$sarah, \$sarahEnc1, '2026-02-20', 'laboratory_test', [
            ['code' => '2345-7', 'text' => 'Fasting Glucose', 'value' => '103', 'units' => 'mg/dL', 'range' => '70-95', 'abnormal' => 'high'],
        ]);

        // ========== DAVID JOHNSON - Type 1 DM + Celiac disease ==========
        \$david = \$addPatient('David', 'Johnson', '1997-04-17', 'Male', 'DAVID-001', '444 Birch Road', 'Seattle', 'WA', '98101');
        \$addAllergy(\$david, 'Penicillin', 'Rash', 'moderate');
        \$addMedicalProblem(\$david, 'Type 1 diabetes mellitus', 'ICD10:E10.9', '2008-10-05');
        \$addMedicalProblem(\$david, 'Celiac disease', 'ICD10:K90.0', '2019-03-22');
        \$addMedicalProblem(\$david, 'Hypothyroidism', 'ICD10:E03.9', '2021-06-01');
        \$addMedication(\$david, 'Insulin lispro', '1:10 carb ratio', 'With meals');
        \$addMedication(\$david, 'Insulin glargine', '18 units', 'Nightly');
        \$addMedication(\$david, 'Levothyroxine', '75mcg', 'Daily');
        \$addInsurance(\$david, 'primary', 'Blue Cross Blue Shield', 'PPO Standard', 'BCBS-44556677', 'GRP-005');
        \$davidEnc1 = \$addEncounter(\$david, '2025-12-18', 'Endocrinology Follow-up');
        \$addVitals(\$david, \$davidEnc1, '2025-12-18', '115', '72', 68, 162, 71, 22.6);
        \$addSoap(\$david, \$davidEnc1, '2025-12-18',
            'David presents for Type 1 DM management. HbA1c improved from 8.4% to 7.6% over past 6 months. Occasional hypoglycemia episodes post-exercise. Adhering to strict gluten-free diet for celiac disease.',
            'BP 115/72, HR 68, BMI 22.6. No peripheral neuropathy. Thyroid non-palpable. Feet exam normal.',
            'Type 1 DM with improved glycemic control. Celiac disease stable on gluten-free diet. Hypothyroidism controlled.',
            'Reduce evening basal insulin to 16 units to reduce nocturnal hypoglycemia. Discuss continuous glucose monitoring. Celiac antibody panel at next visit. TSH in 6 months.'
        );
        \$addLabOrder(\$david, \$davidEnc1, '2025-12-18', 'laboratory_test', [
            ['code' => '4548-4', 'text' => 'Hemoglobin A1c', 'value' => '7.6', 'units' => '%', 'range' => '4.0-5.6', 'abnormal' => 'high'],
            ['code' => '11580-8', 'text' => 'TSH', 'value' => '2.1', 'units' => 'mIU/L', 'range' => '0.5-4.5', 'abnormal' => ''],
        ]);

        // ========== PATRICIA LEE - Rheumatoid Arthritis + Osteoporosis, Methotrexate allergy ==========
        \$patricia = \$addPatient('Patricia', 'Lee', '1966-08-25', 'Female', 'PATRICIA-001', '555 Magnolia Drive', 'Atlanta', 'GA', '30301');
        \$addAllergy(\$patricia, 'Methotrexate', 'Hepatotoxicity', 'severe');
        \$addMedicalProblem(\$patricia, 'Rheumatoid arthritis, seropositive', 'ICD10:M05.79', '2010-02-14');
        \$addMedicalProblem(\$patricia, 'Osteoporosis', 'ICD10:M81.0', '2022-09-30');
        \$addMedication(\$patricia, 'Adalimumab', '40mg', 'Every 2 weeks');
        \$addMedication(\$patricia, 'Prednisone', '5mg', 'Daily');
        \$addMedication(\$patricia, 'Calcium carbonate', '1000mg', 'Daily');
        \$addMedication(\$patricia, 'Vitamin D3', '2000 IU', 'Daily');
        \$addInsurance(\$patricia, 'primary', 'Humana', 'PPO Choice', 'HUM-99001122', 'GRP-006');
        \$patriciaEnc1 = \$addEncounter(\$patricia, '2026-01-14', 'Rheumatology Follow-up');
        \$addVitals(\$patricia, \$patriciaEnc1, '2026-01-14', '130', '82', 76, 148, 62, 27.1);
        \$addSoap(\$patricia, \$patriciaEnc1, '2026-01-14',
            'Patricia reports decreased morning stiffness since starting adalimumab 8 months ago. Joint swelling in hands reduced. Bone density scan showed osteoporosis at lumbar spine (T-score -2.7). Tolerating prednisone at low dose.',
            'BP 130/82, HR 76. Hands: mild synovitis at MCP joints bilaterally, improved. No acute synovitis. No skin rashes. Lymph nodes non-palpable.',
            'RA partially controlled on adalimumab with low-dose prednisone bridge. Osteoporosis with T-score -2.7. Methotrexate contraindicated given prior hepatotoxicity.',
            'Start alendronate 70mg weekly for osteoporosis. Continue adalimumab and prednisone 5mg. Monitor CMP and LFTs in 3 months. Fall prevention counseling. TB screening completed for biologic therapy.'
        );
        \$addLabOrder(\$patricia, \$patriciaEnc1, '2026-01-14', 'laboratory_test', [
            ['code' => '14647-2', 'text' => 'Rheumatoid Factor', 'value' => '85', 'units' => 'IU/mL', 'range' => '<15', 'abnormal' => 'high'],
        ]);

        // ========== MICHAEL BROWN - COPD + CHF + Depression, Cephalosporin allergy ==========
        \$michael = \$addPatient('Michael', 'Brown', '1943-12-10', 'Male', 'MICHAEL-001', '666 Willow Way', 'Boston', 'MA', '02101');
        \$addAllergy(\$michael, 'Cephalosporins', 'Anaphylaxis', 'severe');
        \$addMedicalProblem(\$michael, 'COPD, severe', 'ICD10:J44.1', '2008-06-01');
        \$addMedicalProblem(\$michael, 'Congestive heart failure, systolic', 'ICD10:I50.20', '2018-11-20');
        \$addMedicalProblem(\$michael, 'Major depressive disorder', 'ICD10:F33.1', '2015-04-10');
        \$addMedication(\$michael, 'Tiotropium', '18mcg', 'Daily inhaled');
        \$addMedication(\$michael, 'Furosemide', '40mg', 'Daily');
        \$addMedication(\$michael, 'Sertraline', '100mg', 'Daily');
        \$addMedication(\$michael, 'Carvedilol', '12.5mg', 'BID');
        \$addInsurance(\$michael, 'primary', 'Medicare', 'Part A/B', 'MED-5566778', '');
        \$michaelEnc1 = \$addEncounter(\$michael, '2026-02-03', 'Pulmonology + Cardiology Co-visit');
        \$addVitals(\$michael, \$michaelEnc1, '2026-02-03', '138', '88', 88, 172, 68, 26.1);
        \$addSoap(\$michael, \$michaelEnc1, '2026-02-03',
            'Michael presents with increased dyspnea on exertion over past 2 weeks and 4 lb weight gain. Compliance with tiotropium and diuretic. Depression symptoms stable on sertraline. No fever or productive cough.',
            'BP 138/88, HR 88, RR 18, SpO2 92% on room air. Barrel chest. Diminished breath sounds diffusely. Bilateral basilar crackles. 2+ pitting edema bilateral lower extremities.',
            'COPD exacerbation with concurrent CHF decompensation. Volume overloaded. Depression stable. Cephalosporins must be avoided.',
            'Increase furosemide to 80mg daily for 1 week. Short course prednisone 40mg for COPD exacerbation. Monitor K+ given diuretic. AVOID CEPHALOSPORINS. Pulmonary rehab referral.'
        );
        \$addLabOrder(\$michael, \$michaelEnc1, '2026-02-03', 'laboratory_test', [
            ['code' => '2823-3', 'text' => 'Potassium', 'value' => '3.3', 'units' => 'mEq/L', 'range' => '3.5-5.0', 'abnormal' => 'low'],
        ]);

        // ========== JENNIFER WHITE - Migraine + Anxiety + Fibromyalgia, opioid allergy ==========
        \$jennifer = \$addPatient('Jennifer', 'White', '1983-02-19', 'Female', 'JENNIFER-001', '777 Maple Street', 'Phoenix', 'AZ', '85001');
        \$addAllergy(\$jennifer, 'Codeine', 'Nausea and vomiting', 'moderate');
        \$addAllergy(\$jennifer, 'Tramadol', 'Seizure', 'severe');
        \$addMedicalProblem(\$jennifer, 'Migraine with aura', 'ICD10:G43.119', '2015-09-01');
        \$addMedicalProblem(\$jennifer, 'Generalized anxiety disorder', 'ICD10:F41.1', '2017-12-01');
        \$addMedicalProblem(\$jennifer, 'Fibromyalgia', 'ICD10:M79.3', '2020-07-14');
        \$addMedication(\$jennifer, 'Sumatriptan', '50mg', 'PRN migraine');
        \$addMedication(\$jennifer, 'Sertraline', '150mg', 'Daily');
        \$addMedication(\$jennifer, 'Amitriptyline', '25mg', 'Nightly');
        \$addMedication(\$jennifer, 'Topiramate', '50mg', 'BID prophylaxis');
        \$addInsurance(\$jennifer, 'primary', 'Aetna', 'PPO Plus', 'AET-88990011', 'GRP-007');
        \$jenniferEnc1 = \$addEncounter(\$jennifer, '2026-01-28', 'Neurology Visit');
        \$addVitals(\$jennifer, \$jenniferEnc1, '2026-01-28', '118', '74', 76, 135, 64, 23.2);
        \$addSoap(\$jennifer, \$jenniferEnc1, '2026-01-28',
            'Jennifer presents with increasing migraine frequency — 8-10 headaches per month despite topiramate prophylaxis. Anxiety well-managed on sertraline. Widespread musculoskeletal pain consistent with fibromyalgia flare. Sleep remains poor.',
            'BP 118/74, HR 76. Neurological exam non-focal. Diffuse tender points on fibromyalgia exam. No meningismus. No vision changes.',
            'Refractory migraine, inadequate prophylaxis on topiramate. Fibromyalgia flare. Anxiety controlled. AVOID opioids — codeine and tramadol documented allergies.',
            'Increase topiramate to 100mg BID. Trial CGRP inhibitor. Increase amitriptyline to 50mg for migraine/fibromyalgia. Sleep hygiene counseling. Avoid codeine and tramadol.'
        );

        // ========== JAMES DAVIS - Prostate cancer post-radiation, PSA surveillance ==========
        \$james = \$addPatient('James', 'Davis', '1960-05-07', 'Male', 'JAMES-001', '888 Cedar Court', 'Miami', 'FL', '33101');
        \$addMedicalProblem(\$james, 'Prostate cancer, post-radiation', 'ICD10:Z85.46', '2021-04-01');
        \$addMedicalProblem(\$james, 'Radiation proctitis', 'ICD10:K62.7', '2022-01-10');
        \$addMedicalProblem(\$james, 'Osteoporosis due to androgen deprivation', 'ICD10:M81.8', '2022-08-15');
        \$addMedication(\$james, 'Leuprolide acetate', '22.5mg', 'Every 3 months IM');
        \$addMedication(\$james, 'Alendronate', '70mg', 'Weekly');
        \$addMedication(\$james, 'Calcium citrate', '1000mg', 'Daily');
        \$addInsurance(\$james, 'primary', 'Medicare', 'Part A/B', 'MED-9988776', '');
        \$jamesEnc1 = \$addEncounter(\$james, '2026-02-10', 'Oncology Follow-up');
        \$addVitals(\$james, \$jamesEnc1, '2026-02-10', '125', '78', 70, 188, 70, 27.0);
        \$addSoap(\$james, \$jamesEnc1, '2026-02-10',
            'James presents for post-radiation prostate cancer surveillance. Most recent PSA 0.18. Reports moderate urinary frequency and occasional rectal spotting from radiation proctitis. Hot flashes from ADT. No bone pain.',
            'BP 125/78, HR 70. PSA 0.18, trending down. Abdominal exam normal. No palpable lymphadenopathy. Rectal exam: mild mucosal friability consistent with radiation proctitis.',
            'Prostate cancer in remission, PSA declining on ADT. Radiation proctitis managed conservatively. ADT-induced osteoporosis on bisphosphonate therapy.',
            'Continue ADT (leuprolide) and alendronate. PSA recheck in 3 months. GI referral if proctitis worsens. DEXA scan in 1 year. Return in 3 months.'
        );
        \$addLabOrder(\$james, \$jamesEnc1, '2026-02-10', 'laboratory_test', [
            ['code' => '10508-0', 'text' => 'PSA', 'value' => '0.18', 'units' => 'ng/mL', 'range' => '<4.0', 'abnormal' => ''],
            ['code' => '5198-7', 'text' => 'Testosterone total', 'value' => '18', 'units' => 'ng/dL', 'range' => '270-1070', 'abnormal' => 'low'],
        ]);

        // ========== Sync Recent Patients for Staff ==========
        \$allPids = [
            ['pid' => \$jane],
            ['pid' => \$john],
            ['pid' => \$maria],
            ['pid' => \$robert],
            ['pid' => \$sarah],
            ['pid' => \$david],
            ['pid' => \$patricia],
            ['pid' => \$michael],
            ['pid' => \$jennifer],
            ['pid' => \$james],
        ];
        \$recentSerialized = serialize(\$allPids);
        \$usersRes = \$db->query('SELECT id FROM users WHERE active = 1');
        \$stmt = \$db->prepare('INSERT INTO recent_patients (user_id, patients) VALUES (?, ?) ON DUPLICATE KEY UPDATE patients = ?');
        while (\$user = \$usersRes->fetch_assoc()) {
            \$uid = (string) \$user['id'];
            \$stmt->bind_param('sss', \$uid, \$recentSerialized, \$recentSerialized);
            \$stmt->execute();
        }
        \$stmt->close();

        // ========== Staff Seeding ==========
        \$staff = [['physician', 'Dr. Phil', 'Martin', 'physicians'], ['nurse', 'Nurse', 'Nancy', 'clinicians']];
        foreach (\$staff as \$s) {
            \$username = \$s[0];
            \$check = \$db->query(\"SELECT id FROM users WHERE username = '\$username'\");
            if (\$check->num_rows === 0) {
                \$hash = password_hash('pass', PASSWORD_BCRYPT);
                \$db->query(\"INSERT INTO users (username, fname, lname, authorized, active, calendar) VALUES ('\$username', '{\$s[1]}', '{\$s[2]}', 1, 1, 1)\");
                \$uid = \$db->insert_id;
                \$db->query(\"INSERT INTO users_secure (id, username, password) VALUES (\$uid, '\$username', '\$hash')\");

                \$aroIdRes = \$db->query(\"SELECT id FROM gacl_aro WHERE value = '\$username'\");
                if (\$aroIdRes->num_rows === 0) {
                    \$nextIdRes = \$db->query('SELECT COALESCE(MAX(id), 0) + 1 FROM gacl_aro WHERE id > 0');
                    \$aroId = (int) \$nextIdRes->fetch_row()[0];
                    \$db->query(\"INSERT INTO gacl_aro (id, section_value, value, name) VALUES (\$aroId, 'users', '\$username', '\$username')\");
                    \$groupIdRes = \$db->query(\"SELECT id FROM gacl_aro_groups WHERE value = '{\$s[3]}'\");
                    if (\$groupIdRes->num_rows > 0) {
                        \$groupId = \$groupIdRes->fetch_row()[0];
                        \$db->query(\"INSERT INTO gacl_groups_aro_map (group_id, aro_id) VALUES (\$groupId, \$aroId)\");
                    }
                }
            }
        }
        echo '[copilot-start] Golden patients (10 patients) seeded successfully.' . PHP_EOL;
    "
}

# Seed 30 Synthea-derived patients (MITRE Synthea sample, Apache 2.0 licensed).
# These are additive — they do not replace Jane/John. The SQL file is generated
# offline by docker/build_synthea_seed.py and ships in the image.
ensure_synthea_demo_data() {
    local sql_file="/synthea-seed.sql"
    if [ ! -f "$sql_file" ]; then
        echo "[copilot-start] Synthea seed skipped: $sql_file not found in image."
        return 0
    fi

    echo "[copilot-start] Seeding Synthea demo patients (30 patients from MITRE sample)..."
    "${PHP_BIN}" -r "
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        \$db = new mysqli('${DB_HOST}', '${DB_USER}', '${DB_PASS}', '${DB_NAME}', ${DB_PORT});
        \$db->set_charset('utf8mb4');

        // Skip if Synthea patients are already present (idempotent re-deploy).
        \$res = \$db->query(\"SELECT COUNT(*) AS c FROM patient_data WHERE pubpid LIKE 'SYN-%'\");
        \$existing = (int) (\$res->fetch_assoc()['c'] ?? 0);
        \$res->free();
        if (\$existing >= 30) {
            echo \"[copilot-start] Synthea patients already seeded (\$existing rows). Skipping.\" . PHP_EOL;
            return;
        }

        \$sql = file_get_contents('$sql_file');
        if (\$sql === false || \$sql === '') {
            echo '[copilot-start] Synthea seed file unreadable; skipping.' . PHP_EOL;
            return;
        }

        // multi_query handles the @pid / @enc / @vform session vars correctly
        // (single connection, sequential execution).
        \$ok = \$db->multi_query(\$sql);
        if (!\$ok) {
            echo '[copilot-start] Synthea seed first-statement error: ' . \$db->error . PHP_EOL;
            return;
        }

        // Drain results to surface any per-statement errors.
        \$stmtIdx = 0;
        \$errors = 0;
        do {
            \$stmtIdx++;
            if (\$result = \$db->store_result()) {
                \$result->free();
            }
            if (\$db->errno !== 0) {
                \$errors++;
                if (\$errors <= 3) {
                    echo \"[copilot-start] Synthea SQL stmt #\$stmtIdx error: \" . \$db->error . PHP_EOL;
                }
            }
        } while (\$db->more_results() && \$db->next_result());

        \$res = \$db->query(\"SELECT COUNT(*) AS c FROM patient_data WHERE pubpid LIKE 'SYN-%'\");
        \$count = (int) (\$res->fetch_assoc()['c'] ?? 0);
        \$res->free();

        if (\$errors > 0) {
            echo \"[copilot-start] Synthea seed completed with \$errors statement errors; \$count patients in DB.\" . PHP_EOL;
        } else {
            echo \"[copilot-start] Synthea seed inserted \$count patients successfully.\" . PHP_EOL;
        }
    "
}

apply_copilot_schema() {
    echo "[copilot-start] Applying copilot schema migrations (idempotent)..."
    for sql_file in /copilot-sql/copilot_session.sql \
                    /copilot-sql/copilot_voice_scribe.sql \
                    /copilot-sql/copilot_chart_audit.sql \
                    /copilot-sql/copilot_proposal_review.sql \
                    /copilot-sql/copilot_doctor_edits.sql \
                    /copilot-sql/copilot_answer_review.sql \
                    /copilot-sql/copilot_transcript_quality.sql \
                    /copilot-sql/copilot_live_query_feedback.sql \
                    /copilot-sql/copilot_extracted_facts.sql \
                    /copilot-sql/copilot_guideline_chunks.sql \
                    /copilot-sql/seed_copilot_guidelines.sql \
                    /copilot-sql/seed_copilot_demo_data.sql; do
        [ -f "$sql_file" ] || continue
        "${PHP_BIN}" -r "
            mysqli_report(MYSQLI_REPORT_OFF);
            \$db = new mysqli('${DB_HOST}', '${DB_USER}', '${DB_PASS}', '${DB_NAME}', (int) '${DB_PORT}');
            \$db->set_charset('utf8mb4');
            \$sql = file_get_contents('$sql_file');
            if (\$sql === false) { exit(0); }
            \$db->multi_query(\$sql);
            do {
                \$r = \$db->use_result();
                if (\$r) { \$r->free(); }
            } while (\$db->more_results() && \$db->next_result());
            echo '[copilot-start] Schema applied: $sql_file' . PHP_EOL;
        " 2>/dev/null || echo "[copilot-start] WARN: schema migration returned non-zero for $sql_file (may already be current)"
    done
}

# --- 1. Write sqlconf.php ---
echo "[copilot-start] Writing sqlconf.php..."
mkdir -p "${WEBROOT}/sites/default"
cat > "$SQLCONF" <<PHP
<?php
\$host   = '${DB_HOST}';
\$port   = '${DB_PORT}';
\$login  = '${DB_USER}';
\$pass   = '${DB_PASS}';
\$dbase  = '${DB_NAME}';

\$sqlconf = array();
global \$sqlconf;
\$sqlconf["host"]= \$host;
\$sqlconf["port"] = \$port;
\$sqlconf["login"] = \$login;
\$sqlconf["pass"] = \$pass;
\$sqlconf["dbase"] = \$dbase;

//////////////////////////
//////////////////////////
//////////////////////////
//////DO NOT TOUCH THIS///
\$config = 1; /////////////
//////////////////////////
//////////////////////////
//////////////////////////
\$dbh = '';
\$db_present = '1';
\$config_init = 1;
?>
PHP

# --- 2. Wait for MySQL ---
echo "[copilot-start] Waiting for MySQL at ${DB_HOST}:${DB_PORT}..."
MAX_ATTEMPTS=$((MYSQL_MAX_WAIT_SECONDS / MYSQL_WAIT_INTERVAL_SECONDS))
ATTEMPT=0

until "${PHP_BIN}" -r "
        try {
            \$pdo = new PDO(
                'mysql:host=${DB_HOST};port=${DB_PORT};dbname=${DB_NAME};charset=utf8mb4',
                '${DB_USER}',
                '${DB_PASS}',
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_TIMEOUT => 5,
                ]
            );
            \$pdo->query('SELECT 1');
        } catch (Throwable \$e) {
            fwrite(STDERR, \$e->getMessage() . PHP_EOL);
            exit(1);
        }
    " >/dev/null 2>&1; do
    ATTEMPT=$((ATTEMPT + 1))
    if [ "${ATTEMPT}" -ge "${MAX_ATTEMPTS}" ]; then
        echo "[copilot-start] ERROR: MySQL did not become ready after ${MYSQL_MAX_WAIT_SECONDS}s." >&2
        "${PHP_BIN}" -r "
            try {
                new PDO(
                    'mysql:host=${DB_HOST};port=${DB_PORT};dbname=${DB_NAME};charset=utf8mb4',
                    '${DB_USER}',
                    '${DB_PASS}',
                    [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_TIMEOUT => 5,
                    ]
                );
                fwrite(STDERR, \"Unexpectedly connected during final diagnostic.\" . PHP_EOL);
            } catch (Throwable \$e) {
                fwrite(STDERR, '[copilot-start] Final MySQL error: ' . \$e->getMessage() . PHP_EOL);
                exit(1);
            }
        "
        exit 1
    fi
    echo "[copilot-start] MySQL not ready — retrying in ${MYSQL_WAIT_INTERVAL_SECONDS}s..."
    sleep "${MYSQL_WAIT_INTERVAL_SECONDS}"
done
echo "[copilot-start] MySQL ready."

# --- 2b. Apply copilot schema migrations (idempotent, runs every boot) ---
apply_copilot_schema

# --- 3. First-boot schema import ---
TABLE_COUNT=$("${PHP_BIN}" -r "
    try {
        \$pdo = new PDO(
            'mysql:host=${DB_HOST};port=${DB_PORT};dbname=${DB_NAME};charset=utf8mb4',
            '${DB_USER}',
            '${DB_PASS}',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        \$stmt = \$pdo->query(\"SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${DB_NAME}'\");
        echo (string) \$stmt->fetchColumn();
    } catch (Throwable \$e) {
        fwrite(STDERR, \$e->getMessage() . PHP_EOL);
        exit(1);
    }
" 2>/dev/null || echo 0)

if [ "${TABLE_COUNT:-0}" -lt 10 ]; then
    echo "[copilot-start] First boot: importing OpenEMR schema (takes ~2 min)..."
    "${PHP_BIN}" -r "
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        \$db = new mysqli('${DB_HOST}', '${DB_USER}', '${DB_PASS}', '${DB_NAME}', (int) '${DB_PORT}');
        \$db->set_charset('utf8mb4');
        \$sql = file_get_contents('${WEBROOT}/sql/database.sql');
        if (\$sql === false) {
            fwrite(STDERR, '[copilot-start] Unable to read database.sql' . PHP_EOL);
            exit(1);
        }
        if (!\$db->multi_query(\$sql)) {
            fwrite(STDERR, '[copilot-start] Schema import failed to start.' . PHP_EOL);
            exit(1);
        }
        do {
            if (\$result = \$db->store_result()) {
                \$result->free();
            }
        } while (\$db->more_results() && \$db->next_result());
    "
    echo "[copilot-start] Schema imported."

    # Seed admin login using the same users/users_secure split OpenEMR expects.
    "${PHP_BIN}" -r "
        \$pdo = new PDO(
            'mysql:host=${DB_HOST};port=${DB_PORT};dbname=${DB_NAME};charset=utf8mb4',
            '${DB_USER}', '${DB_PASS}',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        \$hash = password_hash('${OE_PASS}', PASSWORD_BCRYPT);
        \$select = \$pdo->prepare('SELECT id FROM users WHERE username = :username LIMIT 1');
        \$select->execute(['username' => '${OE_USER}']);
        \$userId = \$select->fetchColumn();
        if (!\$userId) {
            \$insertUser = \$pdo->prepare(
                'INSERT INTO users
                    (username, password, fname, lname, authorized, active, calendar, facility_id, info, source, cal_ui)
                 VALUES
                    (:username, :legacy_password, :fname, :lname, 1, 1, 1, 0, :info, 0, 1)'
            );
            \$insertUser->execute([
                'username' => '${OE_USER}',
                'legacy_password' => 'NoLongerUsed',
                'fname' => 'Admin',
                'lname' => 'User',
                'info' => '',
            ]);
            \$userId = (int) \$pdo->lastInsertId();
        }
        \$insertSecure = \$pdo->prepare(
            'INSERT INTO users_secure (id, username, password, last_update_password)
             VALUES (:id, :username, :password, NOW())
             ON DUPLICATE KEY UPDATE
                username = VALUES(username),
                password = VALUES(password),
                last_update_password = VALUES(last_update_password)'
        );
        \$insertSecure->execute([
            'id' => (int) \$userId,
            'username' => '${OE_USER}',
            'password' => \$hash,
        ]);
        echo '[copilot-start] Admin user created.' . PHP_EOL;
    "
else
    echo "[copilot-start] DB already initialized (${TABLE_COUNT} tables). Skipping import."
fi

# --- Sync admin password from OE_PASS env var (runs on every boot) ---
echo "[copilot-start] Syncing admin password from OE_PASS..."
"${PHP_BIN}" -r "
    \$pdo = new PDO(
        'mysql:host=${DB_HOST};port=${DB_PORT};dbname=${DB_NAME};charset=utf8mb4',
        '${DB_USER}', '${DB_PASS}',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    \$hash = password_hash('${OE_PASS}', PASSWORD_BCRYPT);
    \$select = \$pdo->prepare('SELECT id FROM users WHERE username = :username LIMIT 1');
    \$select->execute(['username' => '${OE_USER}']);
    \$userId = \$select->fetchColumn();
    if (\$userId) {
        \$update = \$pdo->prepare(
            'UPDATE users_secure SET password = :password, last_update_password = NOW()
             WHERE id = :id'
        );
        \$update->execute(['id' => (int) \$userId, 'password' => \$hash]);
        echo '[copilot-start] Admin password synced.' . PHP_EOL;
    } else {
        echo '[copilot-start] Admin user not found, skipping password sync.' . PHP_EOL;
    }
"

ensure_openemr_post_install

# --- 3a. Override unsafe logging defaults so LoggingSafetyGate passes ---
echo "[copilot-start] Setting safe logging globals for Co-Pilot..."
"${PHP_BIN}" -r "
    \$pdo = new PDO(
        'mysql:host=${DB_HOST};port=${DB_PORT};dbname=${DB_NAME};charset=utf8mb4',
        '${DB_USER}',
        '${DB_PASS}',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    \$pdo->exec(\"UPDATE globals SET gl_value = '0' WHERE gl_name = 'audit_events_query'\");
    \$pdo->exec(\"UPDATE globals SET gl_value = '1' WHERE gl_name = 'api_log_option'\");
    \$pdo->exec(\"UPDATE globals SET gl_value = '0' WHERE gl_name = 'enable_cdr_new_crp'\");
    echo '[copilot-start] Safe logging globals applied.' . PHP_EOL;
"

# --- 4. Patch REST routes for Clinical Co-Pilot ---
echo "[copilot-start] Registering Clinical Co-Pilot REST routes..."
PATCH_FILE="${WEBROOT}/_rest_routes.inc.php"
if [ -f "$PATCH_FILE" ]; then
    "${PHP_BIN}" -r "
        \$content = file_get_contents('${PATCH_FILE}');
        if (strpos(\$content, 'copilot.inc.php') === false) {
            \$insertion = \"\n// Clinical Co-Pilot route injection\nRestConfig::\$ROUTE_MAP = array_merge(RestConfig::\$ROUTE_MAP, require_once __DIR__ . '/apis/routes/copilot.inc.php');\n\";
            \$newContent = \$content . \$insertion;
            file_put_contents('${PATCH_FILE}', \$newContent);
            echo '[copilot-start] REST routes patched.' . PHP_EOL;
        } else {
            echo '[copilot-start] REST routes already patched.' . PHP_EOL;
        }
    "
fi

# --- 4b. Patch dynamic_finder.php: sqlQuery bind must be array ---
# Upstream OpenEMR bug: sqlQuery($sql, $v['pid']) passes a scalar; ADODB
# requires an array. Patch the base image's file in-place so we don't
# replace the whole file (which would introduce version-skew crashes).
FINDER="${WEBROOT}/interface/main/finder/dynamic_finder.php"
if [ -f "$FINDER" ]; then
    sed -i 's/sqlQuery(\$pd_sql, \$v\['"'"'pid'"'"'\])/sqlQuery(\$pd_sql, [\$v['"'"'pid'"'"']])/g' "$FINDER"
    echo "[copilot-start] dynamic_finder.php sqlQuery bind patched."
fi

# --- 4d. Patch BaseService::search() to add array type hint ---
# The base Docker image ships an older BaseService where search($search, ...) has no
# type hint on $search. PatientService overrides it with array $search, which PHP 8.5
# treats as a fatal LSP violation, crashing every patient search request.
BASESERVICE="${WEBROOT}/src/Services/BaseService.php"
if [ -f "$BASESERVICE" ]; then
    sed -i 's/public function search(\$search,/public function search(array \$search,/g' "$BASESERVICE"
    echo "[copilot-start] BaseService::search() array type hint patched."
fi

# --- 4e. Patch BaseServiceInterface::search() to match the patched BaseService ---
# The pinned base image ships BaseServiceInterface::search($search, ...), while
# BaseService and PatientService are using array $search in our branch. If the
# interface is left unpatched, PHP fatals during bootstrap before login renders.
BASESERVICE_IFACE="${WEBROOT}/src/Services/BaseServiceInterface.php"
if [ -f "$BASESERVICE_IFACE" ]; then
    sed -i 's/public function search(\$search,/public function search(array \$search,/g' "$BASESERVICE_IFACE"
    echo "[copilot-start] BaseServiceInterface::search() array type hint patched."
fi

# --- 4c. Patch custom_bindings.js: null-safe titleDocument check ---
# jqDocument.attr('title') on a document node can return undefined in some jQuery/browser
# combinations. If undefined, ".length" throws TypeError and the tab title stays "Unknown".
# Guard with a truthiness check so all fallbacks (including <title> element) still run.
CB="${WEBROOT}/interface/main/tabs/js/custom_bindings.js"
if [ -f "$CB" ]; then
    sed -i 's/if (titleDocument\.length >= 1)/if (titleDocument \&\& titleDocument.length >= 1)/g' "$CB"
    echo "[copilot-start] custom_bindings.js null-safe titleDocument patched."
fi

# --- 4a. Fix Dashboard 'Loading' state by streamlining default tabs ---
# The default_open_tabs list_options rows may be missing on a fresh DB; INSERT IGNORE
# seeds them from the canonical schema values, then UPDATE activates Calendar only.
echo "[copilot-start] Streamlining default dashboard tabs..."
"${PHP_BIN}" -r "
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    \$db = new mysqli('${DB_HOST}', '${DB_USER}', '${DB_PASS}', '${DB_NAME}', (int) '${DB_PORT}');
    \$db->query(\"INSERT IGNORE INTO list_options (list_id, option_id, title) VALUES ('lists', 'default_open_tabs', 'Default Open Tabs')\");
    \$db->query(\"INSERT IGNORE INTO list_options (list_id, notes, title, seq, option_id, activity) VALUES ('default_open_tabs', 'interface/main/main_info.php', 'Calendar', 10, 'cal', 0)\");
    \$db->query(\"INSERT IGNORE INTO list_options (list_id, notes, title, seq, option_id, activity) VALUES ('default_open_tabs', 'interface/new/new.php', 'Patient Search / Add', 20, 'pat', 0)\");
    \$db->query(\"INSERT IGNORE INTO list_options (list_id, notes, title, seq, option_id, activity) VALUES ('default_open_tabs', 'interface/main/finder/dynamic_finder.php', 'Patient Finder', 30, 'fin', 0)\");
    \$db->query(\"INSERT IGNORE INTO list_options (list_id, notes, title, seq, option_id, activity) VALUES ('default_open_tabs', 'interface/patient_tracker/patient_tracker.php?skip_timeout_reset=1', 'Flow Board', 40, 'flb', 0)\");
    \$db->query(\"INSERT IGNORE INTO list_options (list_id, notes, title, seq, option_id, activity) VALUES ('default_open_tabs', 'interface/main/messages/messages.php?form_active=1', 'Message Inbox', 50, 'msg', 0)\");
    \$db->query(\"UPDATE list_options SET activity = 0 WHERE list_id = 'default_open_tabs'\");
    \$db->query(\"UPDATE list_options SET activity = 1 WHERE list_id = 'default_open_tabs' AND option_id = 'cal'\");
    \$db->query(\"REPLACE INTO globals (gl_name, gl_index, gl_value) VALUES ('default_top_pane', 0, 'main_info.php')\");
    echo '[copilot-start] Dashboard tabs streamlined (Calendar only).' . PHP_EOL;
"

# --- 5. Configure runtime prerequisites ---
patch_session_secure_flags
ensure_php_timezone_ini
ensure_apache_ssl_material

# --- 6. Seed demo data ---
ensure_demo_patient
ensure_extended_demo_data || echo "[copilot-start] WARNING: golden dataset seeding failed — Apache will still start." >&2
ensure_synthea_demo_data || echo "[copilot-start] WARNING: Synthea seed failed — Apache will still start." >&2

# --- 6b. Co-Pilot demo fixtures ---
# SourcesService::describe() computes SHA-256 from disk before the cache lookup;
# without these the available:false regression returns even though the DB seed
# inserts documents/copilot_extracted_facts rows. Layout matches the URLs in
# sql/seed_copilot_demo_data.sql (file:///copilot-demo-fixtures/<name>.pdf).
ensure_openemr_documents_volume() {
    local target="/var/www/localhost/htdocs/openemr/sites/default/documents"
    mkdir -p "${target}"

    for dir in \
        certificates \
        couchdb \
        custom_menus \
        edi \
        era \
        letter_templates \
        logs_and_misc/methods \
        mpdf \
        onsite_portal_documents \
        procedure_results \
        smarty/gacl \
        temp; do
        mkdir -p "${target}/${dir}"
    done

    if [ ! -f "${target}/.htaccess" ]; then
        printf 'Allow From None\nDeny From All\n' > "${target}/.htaccess"
    fi

    chown -R apache:apache "${target}" 2>/dev/null || true
    chmod -R u+rwX,g+rwX "${target}" 2>/dev/null || true
    echo "[copilot-start] OpenEMR documents volume initialized at ${target}"
}

ensure_copilot_fixtures() {
    local target="/var/www/localhost/htdocs/openemr/sites/default/documents/copilot-demo-fixtures"
    if [ ! -d /copilot-fixtures ] || [ -z "$(ls -A /copilot-fixtures 2>/dev/null)" ]; then
        echo "[copilot-start] WARNING: /copilot-fixtures missing or empty; Sources sub-panel will report available:false."
        return 0
    fi
    mkdir -p "${target}"
    cp -n /copilot-fixtures/*.pdf "${target}/" 2>/dev/null || true
    chown -R apache:apache "${target}" 2>/dev/null || true
    chmod 644 "${target}"/*.pdf 2>/dev/null || true
    echo "[copilot-start] Co-Pilot fixtures present: $(ls -1 "${target}" 2>/dev/null | wc -l) PDFs in ${target}"
}
ensure_openemr_documents_volume
ensure_copilot_fixtures

# --- 7. Start Apache in foreground ---
echo "[copilot-start] Starting Apache..."
case "$(basename "${APACHE_BIN}")" in
    apachectl)
        exec "${APACHE_BIN}" -D FOREGROUND
        ;;
    *)
        exec "${APACHE_BIN}" -DFOREGROUND
        ;;
esac

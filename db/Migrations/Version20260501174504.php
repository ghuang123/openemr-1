<?php

/**
 * Doctrine migration: create copilot_smart_token table.
 *
 * Stores SMART-on-FHIR access/refresh/id tokens encrypted at rest. The
 * outbound SMART client (Track 3) is the only writer; the FHIR adapter
 * (Track 2) is the only reader.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Grace Huang <gracexiyuan@gmail.com>
 * @copyright Copyright (c) 2026 OpenEMR Foundation, Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Core\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20260501174504 extends AbstractMigration
{
    use CreateTableTrait;

    public function getDescription(): string
    {
        return 'Add copilot_smart_token table for outbound SMART-on-FHIR client (Track 3).';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->createTable('copilot_smart_token');
        $table->addColumn('id', Types::BIGINT, [
            'unsigned' => true,
            'autoincrement' => true,
            'notnull' => true,
        ]);
        $table->addColumn('user_id', Types::BIGINT, [
            'unsigned' => true,
            'notnull' => true,
        ]);
        $table->addColumn('fhir_iss', Types::STRING, [
            'length' => 512,
            'notnull' => true,
        ]);
        $table->addColumn('patient_fhir_id', Types::STRING, [
            'length' => 128,
            'notnull' => false,
        ]);
        // MEDIUMBLOB — CryptoGen ciphertext is binary; never plaintext on disk.
        $table->addColumn('access_token_encrypted', Types::BLOB, [
            'length' => 16777215, // MEDIUMBLOB
            'notnull' => true,
        ]);
        $table->addColumn('refresh_token_encrypted', Types::BLOB, [
            'length' => 16777215,
            'notnull' => false,
        ]);
        $table->addColumn('id_token_encrypted', Types::BLOB, [
            'length' => 16777215,
            'notnull' => false,
        ]);
        $table->addColumn('expires_at', Types::DATETIME_MUTABLE, [
            'notnull' => true,
        ]);
        $table->addColumn('scopes_json', Types::TEXT, [
            'notnull' => true,
        ]);
        $table->addColumn('last_refresh_at', Types::DATETIME_MUTABLE, [
            'notnull' => false,
        ]);
        $table->addColumn('refresh_failed', Types::SMALLINT, [
            'notnull' => true,
            'default' => 0,
        ]);
        $table->addColumn('created_at', Types::DATETIME_MUTABLE, [
            'notnull' => true,
            'default' => 'CURRENT_TIMESTAMP',
        ]);
        $table->addColumn('updated_at', Types::DATETIME_MUTABLE, [
            'notnull' => true,
            'default' => 'CURRENT_TIMESTAMP',
            'columnDefinition' => 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
        ]);

        $this->addPrimaryKey($table, 'id');
        $table->addUniqueIndex(['user_id', 'fhir_iss'], 'uniq_copilot_smart_token_user_iss');
        $table->addIndex(['expires_at'], 'idx_copilot_smart_token_expires_at');

        $this->createTable($table);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('copilot_smart_token');
    }
}

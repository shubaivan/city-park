<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * «📄 Витяг»: ownership extracts per object. Residents upload once (partial unique index on
 * bot rows); the panel adds versions, the newest being the current one.
 */
final class Version20261223120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'property_extract: ownership extracts per object, with history (files kept privately, outside public/)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE SEQUENCE property_extract_id_seq INCREMENT BY 1 MINVALUE 1 START 1');
        $this->addSql(<<<'SQL'
            CREATE TABLE property_extract (
                id INT NOT NULL,
                account_id INT NOT NULL,
                uploaded_by_id INT DEFAULT NULL,
                stored_name VARCHAR(120) NOT NULL,
                original_name VARCHAR(255) NOT NULL,
                mime_type VARCHAR(64) NOT NULL,
                size_bytes INT NOT NULL,
                sha256 VARCHAR(64) NOT NULL,
                uploaded_by_admin VARCHAR(64) DEFAULT NULL,
                source VARCHAR(16) DEFAULT 'bot' NOT NULL,
                uploaded_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                PRIMARY KEY(id)
            )
        SQL);
        $this->addSql('CREATE INDEX pe_account_idx ON property_extract (account_id)');
        $this->addSql("CREATE UNIQUE INDEX pe_bot_account_uniq ON property_extract (account_id) WHERE (source = 'bot')");
        $this->addSql('CREATE INDEX IDX_67977BA6A2B28FE8 ON property_extract (uploaded_by_id)');
        $this->addSql('ALTER TABLE property_extract ADD CONSTRAINT FK_67977BA69B6B5FBA FOREIGN KEY (account_id) REFERENCES account (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE property_extract ADD CONSTRAINT FK_67977BA6A2B28FE8 FOREIGN KEY (uploaded_by_id) REFERENCES telegram_user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql("COMMENT ON TABLE property_extract IS 'Витяг з реєстру: ownership extracts per object, newest = current; files in the private extracts dir'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE property_extract');
        $this->addSql('DROP SEQUENCE property_extract_id_seq');
    }
}

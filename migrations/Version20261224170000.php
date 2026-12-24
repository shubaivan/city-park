<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'person_document: a person\'s own documents (passport) on the resident card, files in the private store';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE SEQUENCE person_document_id_seq INCREMENT BY 1 MINVALUE 1 START 1');
        $this->addSql(<<<'SQL'
            CREATE TABLE person_document (
                id INT NOT NULL,
                telegram_user_id INT NOT NULL,
                type VARCHAR(16) NOT NULL,
                stored_name VARCHAR(120) NOT NULL,
                original_name VARCHAR(255) NOT NULL,
                mime_type VARCHAR(64) NOT NULL,
                size_bytes INT NOT NULL,
                sha256 VARCHAR(64) NOT NULL,
                uploaded_by_admin VARCHAR(64) NOT NULL,
                uploaded_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                PRIMARY KEY(id)
            )
        SQL);
        $this->addSql('CREATE INDEX pd_user_idx ON person_document (telegram_user_id)');
        $this->addSql('ALTER TABLE person_document ADD CONSTRAINT FK_PD_TELEGRAM_USER FOREIGN KEY (telegram_user_id) REFERENCES telegram_user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql("COMMENT ON TABLE person_document IS 'Person documents (passport) on the resident card; files in the private person-docs dir'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE person_document');
        $this->addSql('DROP SEQUENCE person_document_id_seq');
    }
}

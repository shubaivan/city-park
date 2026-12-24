<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'tenant_request: the owner confirms a tenant in the bot (new and recheck)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE SEQUENCE tenant_request_id_seq INCREMENT BY 1 MINVALUE 1 START 1');
        $this->addSql(<<<'SQL'
            CREATE TABLE tenant_request (
                id INT NOT NULL,
                telegram_user_id INT NOT NULL,
                account_id INT NOT NULL,
                decided_by_id INT DEFAULT NULL,
                kind VARCHAR(16) NOT NULL,
                status VARCHAR(16) NOT NULL,
                created_by VARCHAR(64) NOT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                asked_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                decided_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                reported_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                PRIMARY KEY(id)
            )
        SQL);
        $this->addSql('CREATE INDEX tr_person_idx ON tenant_request (telegram_user_id)');
        $this->addSql('CREATE INDEX tr_status_idx ON tenant_request (status)');
        $this->addSql('CREATE INDEX IDX_TR_ACCOUNT ON tenant_request (account_id)');
        $this->addSql('CREATE INDEX IDX_TR_DECIDED_BY ON tenant_request (decided_by_id)');
        $this->addSql('ALTER TABLE tenant_request ADD CONSTRAINT FK_TR_PERSON FOREIGN KEY (telegram_user_id) REFERENCES telegram_user (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE tenant_request ADD CONSTRAINT FK_TR_ACCOUNT FOREIGN KEY (account_id) REFERENCES account (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE tenant_request ADD CONSTRAINT FK_TR_DECIDED_BY FOREIGN KEY (decided_by_id) REFERENCES telegram_user (id) ON DELETE SET NULL NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql("COMMENT ON TABLE tenant_request IS 'Owner confirms a tenant in the bot: new (unlinked until yes) and recheck (linked before)'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE tenant_request');
        $this->addSql('DROP SEQUENCE tenant_request_id_seq');
    }
}

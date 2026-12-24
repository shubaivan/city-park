<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'telegram_user.contact_keyboard_open: the «поділитися номером» reply keyboard may still be on screen';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE telegram_user ADD contact_keyboard_open BOOLEAN DEFAULT true NOT NULL');
        $this->addSql("COMMENT ON COLUMN telegram_user.contact_keyboard_open IS 'Share-number reply keyboard may still be shown; cleared once the bot removes it'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE telegram_user DROP contact_keyboard_open');
    }
}

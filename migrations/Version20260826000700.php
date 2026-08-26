<?php
declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260826000700 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Persist study or quiz mode on each conversation';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE conversation ADD mode VARCHAR(16) NOT NULL DEFAULT 'study'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE conversation DROP mode');
    }
}

<?php
declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260826000500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Give each book a user-chosen name, its printed title and a cover image';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE document ADD display_name VARCHAR(120) DEFAULT NULL');
        $this->addSql('ALTER TABLE document ADD book_title VARCHAR(500) DEFAULT NULL');
        $this->addSql('ALTER TABLE document ADD cover BYTEA DEFAULT NULL');
        $this->addSql('ALTER TABLE document ADD cover_mime VARCHAR(64) DEFAULT NULL');
        $this->addSql('CREATE INDEX IDX_DOCUMENT_DISPLAY_NAME ON document (owner_id, display_name)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IDX_DOCUMENT_DISPLAY_NAME');
        $this->addSql('ALTER TABLE document DROP cover_mime');
        $this->addSql('ALTER TABLE document DROP cover');
        $this->addSql('ALTER TABLE document DROP book_title');
        $this->addSql('ALTER TABLE document DROP display_name');
    }
}

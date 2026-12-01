<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Artists P6 (docs/features/artists/README.md): the players looking after an artist's page (artist_maintainer) and
 * their claims / requests of a page, decided by an admin (artist_claim).
 */
final class Version20261201022029 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Artist maintainers and artist page claims';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE artist_claim (status VARCHAR(16) NOT NULL, decided_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, decision_note TEXT DEFAULT NULL, id UUID NOT NULL, proposed_name VARCHAR(120) DEFAULT NULL, note TEXT NOT NULL, proof_url VARCHAR(500) DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, decided_by_id UUID DEFAULT NULL, player_id UUID NOT NULL, artist_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_C765EE7499E6F5DF7B00651C ON artist_claim (player_id, status)');
        $this->addSql('CREATE INDEX IDX_C765EE747B00651C8B8E8428 ON artist_claim (status, created_at)');
        $this->addSql('CREATE INDEX IDX_C765EE74E26B496B ON artist_claim (decided_by_id)');
        $this->addSql('CREATE INDEX IDX_C765EE7499E6F5DF ON artist_claim (player_id)');
        $this->addSql('CREATE INDEX IDX_C765EE74B7970CF8 ON artist_claim (artist_id)');
        $this->addSql('CREATE TABLE artist_maintainer (id UUID NOT NULL, since TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, artist_id UUID NOT NULL, player_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_EDDEE17B99E6F5DF ON artist_maintainer (player_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_EDDEE17BB7970CF899E6F5DF ON artist_maintainer (artist_id, player_id)');
        $this->addSql('CREATE INDEX IDX_EDDEE17BB7970CF8 ON artist_maintainer (artist_id)');
        $this->addSql('ALTER TABLE artist_claim ADD CONSTRAINT FK_C765EE74E26B496B FOREIGN KEY (decided_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE artist_claim ADD CONSTRAINT FK_C765EE7499E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE artist_claim ADD CONSTRAINT FK_C765EE74B7970CF8 FOREIGN KEY (artist_id) REFERENCES artist (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE artist_maintainer ADD CONSTRAINT FK_EDDEE17BB7970CF8 FOREIGN KEY (artist_id) REFERENCES artist (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE artist_maintainer ADD CONSTRAINT FK_EDDEE17B99E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE artist_claim DROP CONSTRAINT FK_C765EE74E26B496B');
        $this->addSql('ALTER TABLE artist_claim DROP CONSTRAINT FK_C765EE7499E6F5DF');
        $this->addSql('ALTER TABLE artist_claim DROP CONSTRAINT FK_C765EE74B7970CF8');
        $this->addSql('ALTER TABLE artist_maintainer DROP CONSTRAINT FK_EDDEE17BB7970CF8');
        $this->addSql('ALTER TABLE artist_maintainer DROP CONSTRAINT FK_EDDEE17B99E6F5DF');
        $this->addSql('DROP TABLE artist_claim');
        $this->addSql('DROP TABLE artist_maintainer');
    }
}

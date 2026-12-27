<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'V2: the tables of the software factory, the grooming and the addon marketplace move to the schema v1';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE SCHEMA IF NOT EXISTS v1');
        foreach (['swarm_order', 'swarm_node', 'swarm_message', 'swarm_run', 'agent_session_event', 'agent_session', 'addon_installation', 'grooming_run'] as $table) {
            $this->addSql('ALTER TABLE '.$table.' SET SCHEMA v1');
        }
        $this->addSql('ALTER TABLE project ALTER webhook_events SET DEFAULT \'["shadow_blocker"]\'');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Restore a backup taken before the V2, or check out the tag v1-final.');
    }
}

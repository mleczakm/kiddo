<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261211010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Customer feedback: 0–10 ratings of bookings, lessons and the site, active days and the request preferences';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE feedback_active_day (
                user_id INT NOT NULL,
                day DATE NOT NULL,
                PRIMARY KEY (user_id, day),
                CONSTRAINT fk_feedback_active_day_user FOREIGN KEY (user_id) REFERENCES "user" (id) ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE INDEX IDX_D75EFBC8A76ED395 ON feedback_active_day (user_id)');
        $this->addSql('CREATE INDEX idx_feedback_active_day_day ON feedback_active_day (day)');

        $this->addSql(<<<'SQL'
            CREATE TABLE feedback_preference (
                user_id INT NOT NULL,
                last_asked_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                opted_out_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                PRIMARY KEY (user_id),
                CONSTRAINT fk_feedback_preference_user FOREIGN KEY (user_id) REFERENCES "user" (id) ON DELETE CASCADE
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE feedback_survey (
                id UUID NOT NULL,
                user_id INT NOT NULL,
                source VARCHAR(16) NOT NULL,
                subject VARCHAR(64) NOT NULL,
                workshop_id UUID DEFAULT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                prompted_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                answered_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                score SMALLINT DEFAULT NULL,
                comment TEXT DEFAULT '' NOT NULL,
                PRIMARY KEY (id),
                CONSTRAINT fk_feedback_survey_user FOREIGN KEY (user_id) REFERENCES "user" (id) ON DELETE CASCADE,
                CONSTRAINT fk_feedback_survey_workshop FOREIGN KEY (workshop_id) REFERENCES lesson_metadata (id) ON DELETE SET NULL,
                CONSTRAINT chk_feedback_survey_source CHECK (source IN ('general', 'booking', 'lesson')),
                CONSTRAINT chk_feedback_survey_score CHECK (score BETWEEN 0 AND 10),
                CONSTRAINT chk_feedback_survey_answer CHECK ((score IS NULL) = (answered_at IS NULL)),
                CONSTRAINT chk_feedback_survey_comment CHECK (char_length(comment) <= 2000)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_feedback_survey_subject ON feedback_survey (user_id, source, subject)');
        $this->addSql('CREATE INDEX idx_feedback_survey_created ON feedback_survey (created_at)');
        $this->addSql('CREATE INDEX idx_feedback_survey_answered ON feedback_survey (answered_at)');
        $this->addSql('CREATE INDEX idx_feedback_survey_workshop ON feedback_survey (workshop_id)');
        $this->addSql('CREATE INDEX IDX_9013AFB2A76ED395 ON feedback_survey (user_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE feedback_survey');
        $this->addSql('DROP TABLE feedback_preference');
        $this->addSql('DROP TABLE feedback_active_day');
    }
}

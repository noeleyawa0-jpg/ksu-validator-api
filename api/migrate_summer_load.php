<?php
// CLI only: add the separate Article 4, Section 3 Mid-Year course type.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/summer_load_helpers.php';

function migrate_summer_load_type(PDO $pdo): void {
    $column = $pdo->prepare("SELECT IS_NULLABLE FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='subjects' AND COLUMN_NAME='summer_load_type' LIMIT 1");
    $column->execute();
    $nullable = $column->fetchColumn();
    if ($nullable === false) {
        $pdo->exec('ALTER TABLE subjects ADD COLUMN summer_load_type VARCHAR(24) NULL DEFAULT NULL');
        $nullable = 'YES';
    }

    // Carry forward the previous Major/Minor summer classification as the
    // initial mapping. Admins can correct any course in the curriculum editor.
    $pdo->exec("UPDATE subjects SET summer_load_type = CASE
        WHEN LOWER(TRIM(COALESCE(subject_category, ''))) = 'minor' THEN 'non_laboratory'
        ELSE 'technical_lab' END
        WHERE summer_load_type IS NULL OR summer_load_type NOT IN ('technical_lab','non_laboratory')");

    if (strtoupper((string)$nullable) === 'YES') {
        $pdo->exec("ALTER TABLE subjects MODIFY COLUMN summer_load_type VARCHAR(24) NOT NULL DEFAULT 'technical_lab'");
    }
}

migrate_summer_load_type(db());
echo "Mid-Year load classification is ready.\n";

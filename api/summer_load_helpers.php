<?php
// Article 4, Section 3 Mid-Year load classifications and limits.

function legacy_summer_load_type(?string $subjectCategory): string {
    return strtolower(trim((string)$subjectCategory)) === 'minor'
        ? 'non_laboratory'
        : 'technical_lab';
}

function summer_load_type_for_subject(array $subject): string {
    $type = strtolower(trim((string)($subject['summer_load_type'] ?? '')));
    if (in_array($type, ['technical_lab', 'non_laboratory'], true)) return $type;
    return legacy_summer_load_type($subject['subject_category'] ?? 'major');
}

function summer_load_unit_limit(bool $graduating, string $type): float {
    if ($type === 'technical_lab') return $graduating ? 9.0 : 6.0;
    return $graduating ? 12.0 : 9.0;
}

function summer_load_type_label(string $type): string {
    return $type === 'technical_lab' ? 'technical/laboratory' : 'non-laboratory';
}

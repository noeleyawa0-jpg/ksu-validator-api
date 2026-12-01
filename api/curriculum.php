<?php
// api/curriculum.php -> GET /api/curriculum.php?program=BSIT

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/token.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') error_response('Method not allowed', 405);

$session = current_session();
if (!$session) error_response('Unauthorized', 401);

$programCode = trim($_GET['program'] ?? '');
$section = trim($_GET['section'] ?? '');

// Chairpersons are permanently scoped to the program encoded in their
// signed session token. They must never be able to request another
// program's curriculum by changing the query-string parameter.
if (($session['role'] ?? '') === 'chairperson') {
    $programCode = trim($session['program'] ?? '');
    if ($programCode === '') error_response('Chairperson program is not configured.', 403);
}
$semesterFilter = isset($_GET['semester']) ? (int)$_GET['semester'] : 0;
$yearLevelFilter = isset($_GET['yearLevel']) ? (int)$_GET['yearLevel'] : 0;
if ($programCode === '') error_response('Missing program parameter.');
if ($semesterFilter !== 0 && !in_array($semesterFilter, [1,2,3], true)) error_response('Invalid semester.');
if ($yearLevelFilter !== 0 && ($yearLevelFilter < 1 || $yearLevelFilter > 5)) error_response('Invalid year level.');

$pdo = db();
$curStmt = $pdo->prepare('SELECT * FROM curricula WHERE program_code = ? LIMIT 1');
$curStmt->execute([$programCode]);
$curriculum = $curStmt->fetch();
if (!$curriculum) error_response('Curriculum not found.', 404);

$requestedTerm = trim($_GET['termCode'] ?? '');
$termStmt = $pdo->query('SELECT term_code, semester FROM academic_terms WHERE is_current=1 ORDER BY term_code DESC LIMIT 1');
$activeTerm = $termStmt->fetch();
$currentTerm = $activeTerm['term_code'] ?? null;
if (!$currentTerm) error_response('No current academic term is configured.', 409);
$termCode = $requestedTerm !== '' ? $requestedTerm : $currentTerm;
$fullCatalog = ($_GET['view'] ?? '') === 'catalog' && ($session['role'] ?? '') === 'admin';
if (($session['role'] ?? '') === 'student') {
    // Students can only browse enrollable offerings for the active semester.
    $termCode = $currentTerm;
    $semesterFilter = (int)$activeTerm['semester'];
} elseif ($requestedTerm === '' && $semesterFilter === 0) {
    $semesterFilter = (int)$activeTerm['semester'];
}

if ($fullCatalog) {
    // One complete offering set per semester, rather than a union that would
    // resurrect removed subjects or repeat every historical copy. The active
    // semester uses its exact current-term set (even if deliberately empty).
    $sql = 'SELECT * FROM subjects WHERE program_code = ? AND (
        (semester = ? AND term_code = ?) OR
        (semester <> ? AND term_code = (
            SELECT MAX(t.term_code) FROM academic_terms t
            WHERE t.semester = subjects.semester AND (
                EXISTS (SELECT 1 FROM subjects c WHERE c.program_code = subjects.program_code
                    AND c.semester = subjects.semester AND c.term_code = t.term_code)
                OR EXISTS (SELECT 1 FROM term_offering_rollovers r
                    WHERE r.program_code = subjects.program_code AND r.term_code = t.term_code)
            )
        )))';
    $params = [$programCode, (int)$activeTerm['semester'], $currentTerm, (int)$activeTerm['semester']];
    $semesterFilter = 0;
} else {
    $sql = 'SELECT * FROM subjects WHERE program_code = ? AND term_code = ?';
    $params = [$programCode, $termCode];
}
if ($semesterFilter !== 0) { $sql .= ' AND semester = ?'; $params[] = $semesterFilter; }
if ($yearLevelFilter !== 0) { $sql .= ' AND year_level = ?'; $params[] = $yearLevelFilter; }
if ($section !== '') { $sql .= ' AND section = ?'; $params[] = $section; }
$sql .= ' ORDER BY year_level ASC, semester ASC, sub_code ASC, subject_id ASC';
$subStmt = $pdo->prepare($sql);
$subStmt->execute($params);
$subjects = $subStmt->fetchAll();

$prereqStmt = $pdo->prepare('
    SELECT p.sub_code
    FROM subject_prerequisites sp
    JOIN subjects p ON p.subject_id = sp.prereq_subject_id
    WHERE sp.subject_id = ?
    ORDER BY p.sub_code, p.subject_id
');

$subjectsOut = array_map(function ($s) use ($prereqStmt) {
    $prereqStmt->execute([(int)$s['subject_id']]);
    $prereqs = array_column($prereqStmt->fetchAll(), 'sub_code');
    return [
        'subjectId' => (int)$s['subject_id'],
        'curriculumSubjectId' => !empty($s['curriculum_subject_id']) ? (int)$s['curriculum_subject_id'] : null,
        'programCode' => $s['program_code'],
        'termCode' => $s['term_code'],
        'requiredStanding' => (int)($s['required_standing'] ?? 0),
        'subCode' => $s['sub_code'],
        'schedCode' => $s['sched_code'],
        'description' => $s['description'],
        'units' => (float)$s['units'],
        'schedule' => $s['schedule'],
        'section' => $s['section'],
        'instructor' => $s['instructor'],
        'prerequisites' => $prereqs,
        'exclusive' => (bool)$s['is_exclusive'],
        'subjectCategory' => $s['subject_category'] ?? 'major',
        'summerLoadType' => $s['summer_load_type'] ?? 'technical_lab',
        'yearLevel' => (int)$s['year_level'],
        'semester' => (int)$s['semester'],
    ];
}, $subjects);

respond([
    'programCode' => $curriculum['program_code'],
    'programName' => $curriculum['program_name'],
    'department' => $curriculum['department'],
    'effectiveSchoolYear' => $curriculum['effective_school_year'],
    'termCode' => $termCode,
    'subjects' => $subjectsOut,
]);

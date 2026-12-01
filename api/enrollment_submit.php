<?php
// api/enrollment_submit.php -> POST /api/enrollment_submit.php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/token.php';
require_once __DIR__ . '/academic_term_helpers.php';
require_once __DIR__ . '/subject_standing.php';
require_once __DIR__ . '/year_standing.php';
require_once __DIR__ . '/summer_load_helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') error_response('Method not allowed', 405);
$session=current_session();
if (!$session || ($session['role']??'')!=='student') error_response('Unauthorized',401);

$body=json_body();
$requestId=$body['id'] ?? ('REQ-'.time().random_int(100,999));
$studentId=trim((string)($body['studentId']??''));
$schoolYear=trim((string)($body['schoolYear']??''));
$term=trim((string)($body['term']??''));
$termCode=trim((string)($body['termCode']??''));
$selectedSection=trim((string)($body['section']??''));
$type=$body['type']??'regular';
$subjects=$body['subjects']??[];

if (($session['sub']??'')==='' || $studentId!==$session['sub']) error_response('Student account mismatch.',403);
if($studentId===''||$schoolYear===''||$term===''||$termCode===''||$selectedSection===''||empty($subjects)) error_response('studentId, schoolYear, term, termCode, section, and at least one subject are required.');

$pdo=db();
$pdo->beginTransaction();
try {
    $studentStmt=$pdo->prepare('SELECT program, year_level, enrollment_type FROM users WHERE id=? AND role="student" LIMIT 1');
    $studentStmt->execute([$studentId]); $student=$studentStmt->fetch();
    if(!$student||!$student['program']) error_response('Student program not found.',400);
    $program=$student['program']; $yearLevel=(int)$student['year_level'];
    $enrollmentType=strtolower((string)($student['enrollment_type'] ?? 'regular'));
    $probationTermStmt=$pdo->prepare('SELECT term_code FROM academic_records WHERE student_id=? AND term_code IS NOT NULL GROUP BY term_code ORDER BY MAX(id) DESC LIMIT 1');
    $probationTermStmt->execute([$studentId]); $probationTerm=$probationTermStmt->fetchColumn();
    $probationCountStmt=$pdo->prepare('SELECT COUNT(*) AS total, SUM(CASE WHEN passed=0 THEN 1 ELSE 0 END) AS failed FROM academic_records WHERE student_id=? AND term_code=?');
    $probationCountStmt->execute([$studentId,$probationTerm ?: '']); $pc=$probationCountStmt->fetch() ?: ['total'=>0,'failed'=>0];
    $probationTotal=(int)($pc['total']??0); $probationFailed=(int)($pc['failed']??0);
    $isOnProbation=$probationTotal>0 && ($probationFailed/$probationTotal)>=0.5;

    $termStmt=$pdo->prepare('SELECT term_code, school_year, term_name, semester FROM academic_terms WHERE term_code=? AND is_current=1 LIMIT 1');
    $termStmt->execute([$termCode]); $currentTerm=$termStmt->fetch();
    if(!$currentTerm) { $pdo->rollBack(); error_response('The selected academic term is no longer current. Refresh the app and try again.',409); }
    if($currentTerm['school_year']!==$schoolYear || academic_term_name((int)$currentTerm['semester'])!==$term) { $pdo->rollBack(); error_response('Academic term information is out of date. Refresh the app.',409); }

    $existingStmt=$pdo->prepare('SELECT id FROM enrollment_requests WHERE student_id=? AND term_code=? ORDER BY submitted_at ASC LIMIT 1 FOR UPDATE');
    $existingStmt->execute([$studentId,$termCode]);
    if($existingStmt->fetch()) { $pdo->rollBack(); error_response('You already submitted a pre-enrollment request for this term. Please use Tracking to view its status.',409); }


    $sectionCheck=$pdo->prepare('SELECT COUNT(*) AS c FROM subjects WHERE program_code=? AND year_level=? AND semester=? AND term_code=? AND section=?');
    $sectionCheck->execute([$program,$yearLevel,(int)$currentTerm['semester'],$termCode,$selectedSection]);
    if((int)$sectionCheck->fetch()['c']===0) { $pdo->rollBack(); error_response('Selected section is not available for your program, year level, and current semester.',400); }
    $sectionCapacityStmt=$pdo->prepare('SELECT capacity FROM section_capacities WHERE term_code=? AND program_code=? AND year_level=? AND section=? LIMIT 1');
    $sectionCapacityStmt->execute([$termCode,$program,$yearLevel,$selectedSection]);
    $sectionCapRow=$sectionCapacityStmt->fetch();
    $sectionCapacity=$sectionCapRow ? (int)$sectionCapRow['capacity'] : 40;
    $sectionCountStmt=$pdo->prepare('SELECT COUNT(*) FROM enrollment_requests er JOIN users u ON u.id=er.student_id WHERE er.term_code=? AND er.selected_section=? AND u.program=? AND u.year_level=?');
    $sectionCountStmt->execute([$termCode,$selectedSection,$program,$yearLevel]);
    if((int)$sectionCountStmt->fetchColumn() >= $sectionCapacity) { $pdo->rollBack(); error_response('Your selected physical section is full. Choose another available section or contact your chairperson.',409); }

    $subjectStmt=$pdo->prepare('SELECT * FROM subjects WHERE subject_id=? AND semester=? AND term_code=? LIMIT 1');
    $homeEquivalentStmt=$pdo->prepare('SELECT COUNT(*) FROM curriculum_subjects WHERE program_code=? AND LOWER(TRIM(description))=LOWER(TRIM(?)) AND units=? AND is_active=1');
    $prereqStmt=$pdo->prepare('SELECT p.sub_code FROM subject_prerequisites sp JOIN subjects p ON p.subject_id=sp.prereq_subject_id WHERE sp.subject_id=? ORDER BY p.sub_code,p.subject_id');
    $gradeStmt=$pdo->prepare('SELECT grade, passed FROM academic_records WHERE student_id=? AND sub_code=? ORDER BY id DESC LIMIT 1');
    $countOfferingStmt=$pdo->prepare('SELECT COUNT(DISTINCT er.id) AS enrolled FROM enrollment_requests er JOIN request_subjects rs ON rs.request_id=er.id WHERE er.term_code=? AND rs.subject_id=? AND rs.status<>"rejected"');
    $capacityOfferingStmt=$pdo->prepare('SELECT capacity FROM subject_capacities WHERE subject_id=? LIMIT 1');

    // Create the parent enrollment request before its request_subjects rows.
    // request_subjects.request_id references enrollment_requests.id, so omitting
    // this insert causes the submission transaction to fail with a foreign-key
    // error and the app only sees "Failed to save submission."
    $insertRequestStmt=$pdo->prepare('INSERT INTO enrollment_requests (id,student_id,school_year,term,term_code,selected_section,type,submitted_at) VALUES (?,?,?,?,?,?,?,CURRENT_TIMESTAMP)');
    $insertRequestStmt->execute([$requestId,$studentId,$schoolYear,$term,$termCode,$selectedSection,$type]);

    $insertStmt=$pdo->prepare('INSERT INTO request_subjects (request_id,sub_code,subject_id,local_check,status) VALUES (?,?,?,?,"pending")');

    // Fourth-year regular semesters allow 30 units. Article 4, Section 3
    // sets separate Mid-Year caps by subject type and graduating standing.
    $totalUnits = 0.0; $technicalLabUnits=0.0; $nonLaboratoryUnits=0.0;
    $seen=[];
    $nstpTracks=[];
    $standingProgress=null;
    $isGraduatingStudent=false;
    if ((int)$currentTerm['semester']===3) {
        $standingProgress=student_standing_progress($pdo,$studentId,$program);
        // The app classifies senior standing at Year 4 (75% completion or
        // all lower-year subjects cleared); only that standing gets the
        // graduating-student Mid-Year caps.
        $isGraduatingStudent=$yearLevel>=4 && classified_year($standingProgress)===4;
    }
    foreach($subjects as $sub) {
        $subjectId=(int)($sub['subjectId']??0);
        if($subjectId<=0 || isset($seen[$subjectId])) { $pdo->rollBack(); error_response('Each selected subject must include a unique subjectId.',400); }
        $seen[$subjectId]=true;

        $subjectStmt->execute([$subjectId,(int)$currentTerm['semester'],$termCode]);
        $offering=$subjectStmt->fetch();
        if(!$offering){$pdo->rollBack();error_response('One or more selected subjects is not offered in the current semester.',400);}
        if (required_subject_standing($offering)>=2 && $standingProgress===null) $standingProgress=student_standing_progress($pdo,$studentId,$program);
        if (!subject_standing_allowed($student, $offering,$standingProgress)) {
            $pdo->rollBack();
            error_response($offering['sub_code'].' requires Year '.required_subject_standing($offering).' standing.',409);
        }

        $units=(float)$offering['units']; $totalUnits += $units;
        if((int)$currentTerm['semester']===3){
            $loadType=summer_load_type_for_subject($offering);
            if($loadType==='technical_lab') $technicalLabUnits += $units;
            else $nonLaboratoryUnits += $units;
            $loadUnits=$loadType==='technical_lab' ? $technicalLabUnits : $nonLaboratoryUnits;
            $loadLimit=summer_load_unit_limit($isGraduatingStudent,$loadType);
            if($loadUnits>$loadLimit){
                $studentType=$isGraduatingStudent ? 'graduating' : 'non-graduating';
                $pdo->rollBack();
                error_response('Mid-Year enrollment for '.$studentType.' students is limited to '.$loadLimit.' units of '.summer_load_type_label($loadType).' subjects.',409);
            }
        }
        $maxUnits=$isOnProbation?15.0:($yearLevel===4 && (int)$currentTerm['semester']!==3 ? 30.0 : 26.0);
        if($totalUnits>$maxUnits){$pdo->rollBack();error_response($isOnProbation?'Academic probation limits your enrollment load to 15 units.':'Your selected subjects exceed the maximum '.$maxUnits.'-unit load.',409);}

        $nstpCode=strtoupper(str_replace(' ', '', trim((string)$offering['sub_code'])));
        if(in_array($nstpCode, ['NSTP11','NSTP11-A','NSTP12-A','NSTP12-B'], true)) {
            $nstpTracks[]=$nstpCode;
        }

        // Official year standing does not limit subject choices. A home-program
        // subject from another year is valid when its prerequisites and any
        // explicit standing requirement are met. Every offering remains tied to
        // the active term, its own capacity, and the selected student's program.
        $isHomeOffering = $offering['program_code'] === $program;
        if(!$isHomeOffering){
            $homeEquivalentStmt->execute([$program,$offering['description'],$units]);
            if((int)$homeEquivalentStmt->fetchColumn()===0){
                $pdo->rollBack(); error_response('Cross-department enrollment is allowed only for an equivalent home-curriculum subject with matching description and sufficient units.',409);
            }
        }

        $prereqStmt->execute([$subjectId]);
        foreach($prereqStmt->fetchAll() as $pr) {
            $gradeStmt->execute([$studentId,$pr['sub_code']]);
            $g=$gradeStmt->fetch();
            if(!$g || !(bool)$g['passed']) {
                $pdo->rollBack(); error_response('You are not eligible for '.$offering['sub_code'].' because prerequisite '.$pr['sub_code'].' is not completed.',409);
            }
        }

        $gradeStmt->execute([$studentId,$offering['sub_code']]);
        $ownGrade=$gradeStmt->fetch();
        if($ownGrade && (bool)$ownGrade['passed']) {
            $pdo->rollBack(); error_response('You already completed '.$offering['sub_code'].'.',409);
        }

        $countOfferingStmt->execute([$termCode,$subjectId]);
        $enrolledOffering=(int)($countOfferingStmt->fetch()['enrolled']??0);
        $capacityOfferingStmt->execute([$subjectId]);
        $capRow=$capacityOfferingStmt->fetch(); $offeringCapacity=$capRow ? (int)$capRow['capacity'] : 40;
        if($enrolledOffering >= $offeringCapacity) {
            $pdo->rollBack(); error_response('The selected subject '.$offering['sub_code'].' is full.',409);
        }

        $insertStmt->execute([$requestId,$offering['sub_code'],$subjectId,$sub['localCheck']??'eligible']);
    }

    // NSTP is a track: ROTC (NSTP 11 -> NSTP 12-B) OR CWTS
    // (NSTP 11-A -> NSTP 12-A). Never allow both first-semester tracks,
    // nor a second-semester continuation from the wrong track.
    $nstpTracks=array_values(array_unique($nstpTracks));
    if(in_array('NSTP11', $nstpTracks, true) && in_array('NSTP11-A', $nstpTracks, true)) {
        $pdo->rollBack();
        error_response('Choose only one NSTP 11 track: NSTP 11 (ROTC) or NSTP 11-A (CWTS).',409);
    }
    if(in_array('NSTP12-A', $nstpTracks, true) && in_array('NSTP12-B', $nstpTracks, true)) {
        $pdo->rollBack();
        error_response('Choose only one NSTP 12 continuation track.',409);
    }

    // If the student has already passed NSTP 11, the CWTS continuation
    // NSTP 12-A is the correct track; if NSTP 11-A was passed, NSTP 12-B
    // is not valid. This prevents bypassing the track rule through manual
    // API requests.
    $nstpHistoryStmt=$pdo->prepare('SELECT sub_code FROM academic_records WHERE student_id=? AND passed=1 AND sub_code IN ("NSTP 11","NSTP 11-A")');
    $nstpHistoryStmt->execute([$studentId]);
    $passedNstp=array_map(fn($r)=>strtoupper(str_replace(' ', '', trim((string)$r['sub_code']))), $nstpHistoryStmt->fetchAll());
    if(in_array('NSTP11', $passedNstp, true) && in_array('NSTP12-A', $nstpTracks, true)) {
        $pdo->rollBack();
        error_response('NSTP 12-A (CWTS) requires the NSTP 11-A track.',409);
    }
    if(in_array('NSTP11-A', $passedNstp, true) && in_array('NSTP12-B', $nstpTracks, true)) {
        $pdo->rollBack();
        error_response('NSTP 12-B (ROTC) requires the NSTP 11 track.',409);
    }

    $pdo->commit();
} catch(Throwable $e) {
    if($pdo->inTransaction())$pdo->rollBack(); error_log('Enrollment submission failed: '.$e->getMessage()); error_response('Failed to save submission.',500);
}
respond(['status'=>'ok','requestId'=>$requestId],201);

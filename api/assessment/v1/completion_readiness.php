<?php

/**
 * Returns non-blocking CQI information before an assessment is finalized.
 * Closing remains permitted; the frontend uses these counts only to warn the
 * user about unfinished Gap Analysis, Action Plan, or Gap Closure work.
 */

require_once __DIR__ . '/../../auth_api.php';
require_once __DIR__ . '/../../assets/conn/db.php';
require_once __DIR__ . '/../../core/AssessmentAccess.php';

Security::requireMethod('GET');

try {
    $assessmentId = (int)($_GET['assessment_id'] ?? 0);
    $facId = SessionManager::facilityId();

    if ($assessmentId <= 0) {
        Response::validation(['assessment_id' => 'assessment_id is required']);
    }

    AssessmentAccess::requireEditableByCurrentUser($con, $assessmentId, $facId);

    $assessment = $con->prepare('SELECT assessment_id FROM assessment_master WHERE assessment_id = ? AND fac_id_fk = ? LIMIT 1');
    $assessment->bind_param('ii', $assessmentId, $facId);
    $assessment->execute();
    if (!$assessment->get_result()->fetch_assoc()) {
        Response::notFound('Assessment not found for this facility');
    }

    $gaps = $con->prepare('SELECT COUNT(*) AS total FROM assessment_response WHERE assessment_id = ? AND score < 2');
    $gaps->bind_param('i', $assessmentId);
    $gaps->execute();
    $gapCount = (int)($gaps->get_result()->fetch_assoc()['total'] ?? 0);

    $plans = $con->prepare("SELECT COUNT(*) AS total, SUM(CASE WHEN UPPER(COALESCE(status, '')) NOT IN ('COMPLETED', 'CLOSED') THEN 1 ELSE 0 END) AS open_total FROM assessment_action_plan WHERE assessment_id = ?");
    $plans->bind_param('i', $assessmentId);
    $plans->execute();
    $planRow = $plans->get_result()->fetch_assoc() ?: [];

    $missing = $con->prepare('SELECT COUNT(*) AS total FROM assessment_response r LEFT JOIN assessment_action_plan ap ON ap.assessment_id = r.assessment_id AND ap.dept_id = r.dept_id AND ap.checkpoint_id = r.checkpoint_id WHERE r.assessment_id = ? AND r.score < 2 AND ap.action_plan_id IS NULL');
    $missing->bind_param('i', $assessmentId);
    $missing->execute();
    $missingPlanCount = (int)($missing->get_result()->fetch_assoc()['total'] ?? 0);

    Response::success('Completion readiness fetched successfully', [
        'gap_count' => $gapCount,
        'action_plan_count' => (int)($planRow['total'] ?? 0),
        'open_action_plan_count' => (int)($planRow['open_total'] ?? 0),
        'gaps_without_action_plan_count' => $missingPlanCount
    ]);
} catch (Throwable $e) {
    Response::serverError($e->getMessage());
}

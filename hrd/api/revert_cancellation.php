<?php
ob_start();
ini_set('display_errors', 0);

require_once __DIR__ . '/../../../includes/bootstrap.php';
require_once __DIR__ . '/../inc/audit_log.php';

ob_clean();
header('Content-Type: application/json; charset=utf-8');

if (strtolower($_SESSION['type'] ?? '') !== 'hrd') {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Access denied.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Invalid request method.']);
    exit;
}

$csrfToken = trim($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['_csrf'] ?? '');
if (!validateCsrfToken($csrfToken)) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Invalid CSRF token.']);
    exit;
}

$requestId     = filter_input(INPUT_POST, 'requestId', FILTER_VALIDATE_INT);
$reviewRemarks = mb_substr(trim($_POST['review_remarks'] ?? ''), 0, 1000);

if (!$requestId) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid request ID.']);
    exit;
}

$reviewedBy = $_SESSION['name'] ?? $_SESSION['username'];

try {
    $fetch = $conn->prepare("
        SELECT cr.*,
               CONCAT(p.fname, ' ', COALESCE(NULLIF(p.mname,''),''), ' ', p.lname) AS participant_name,
               p.email AS participant_email,
               t.name AS training_name,
               (r.id IS NULL OR p.id IS NULL) AS is_orphaned
        FROM   otrs_cancellation_requests cr
        LEFT JOIN otrs_registrations r ON r.id = cr.enrollment_id
        LEFT JOIN otrs_participants  p ON p.id = cr.participant_id
        LEFT JOIN otrs_trainings     t ON t.id = cr.training_id
        WHERE  cr.id = :id
        LIMIT  1
    ");
    $fetch->execute([':id' => $requestId]);
    $req = $fetch->fetch(PDO::FETCH_ASSOC);

    if (!$req) {
        echo json_encode(['status' => 'error', 'message' => 'Cancellation request not found.']);
        exit;
    }
    if ($req['status'] !== 'approved') {
        echo json_encode(['status' => 'error', 'message' => 'This request is ' . $req['status'] . ' — only approved requests can be reverted.']);
        exit;
    }
    if ($req['is_orphaned']) {
        echo json_encode(['status' => 'error', 'message' => 'The associated registration or participant record no longer exists. This request cannot be reverted.']);
        exit;
    }
    if ($req['pre_cancel_payment_status'] === null || $req['pre_cancel_registration_status'] === null) {
        echo json_encode(['status' => 'error', 'message' => 'This cancellation was approved before reversion tracking was added and cannot be auto-reverted. Restore the registration manually.']);
        exit;
    }

    // Block if a waitlisted participant was already promoted into the slot this cancellation freed.
    $conflict = $conn->prepare("
        SELECT w.id, CONCAT_WS(' ', TRIM(p.fname), TRIM(p.lname)) AS participant_name
        FROM   otrs_waitlist w
        JOIN   otrs_participants p ON p.id = w.participant_id
        WHERE  w.training_id = :tid AND w.status = 'promoted' AND w.promoted_at >= :reviewed_at
        ORDER  BY w.promoted_at ASC
        LIMIT  1
    ");
    $conflict->execute([
        ':tid'         => (int)$req['training_id'],
        ':reviewed_at' => $req['reviewed_at'],
    ]);
    $promotedRow = $conflict->fetch(PDO::FETCH_ASSOC);

    if ($promotedRow) {
        echo json_encode([
            'status'  => 'error',
            'message' => 'Cannot revert — this slot was already given to ' . $promotedRow['participant_name'] . ' from the waitlist. Cancel their registration first, then revert.',
        ]);
        exit;
    }

    $conn->beginTransaction();

    $conn->prepare("
        UPDATE otrs_registrations SET
            payment_status      = :pay,
            registration_status = :reg,
            updated_at           = NOW()
        WHERE id = :eid
    ")->execute([
        ':pay' => $req['pre_cancel_payment_status'],
        ':reg' => $req['pre_cancel_registration_status'],
        ':eid' => $req['enrollment_id'],
    ]);

    // Mirror process_cancellation.php's increment guard: only decrement if approval actually
    // freed a slot (i.e. the registration wasn't already 'cancelled' before it was approved).
    if ($req['pre_cancel_payment_status'] !== 'cancelled') {
        $conn->prepare("UPDATE otrs_trainings SET slots = slots - 1 WHERE id = :tid AND slots > 0")
             ->execute([':tid' => (int)$req['training_id']]);
    }

    $conn->prepare("
        UPDATE otrs_cancellation_requests SET
            status         = 'reverted',
            reviewed_by    = :reviewed_by,
            reviewed_at    = NOW(),
            review_remarks = :review_remarks
        WHERE id = :id
    ")->execute([
        ':reviewed_by'    => $reviewedBy,
        ':review_remarks' => $reviewRemarks,
        ':id'             => $requestId,
    ]);

    $conn->prepare("
        INSERT INTO otrs_cancellation_logs
            (request_id, action, actor, actor_location, remarks, created_at)
        VALUES
            (:rid, 'reverted', :actor, 'hrd', :remarks, NOW())
    ")->execute([
        ':rid'     => $requestId,
        ':actor'   => $reviewedBy,
        ':remarks' => $reviewRemarks,
    ]);

    $conn->commit();

    // Notify FO users by email (silent on failure — never block the response)
    try {
        $foLocation = $req['requested_by_location'] ?? '';
        if ($foLocation !== '') {
            $emailStmt = $conn->prepare(
                "SELECT email, name FROM users_cscro8
                 WHERE type = :location AND email IS NOT NULL AND email <> ''"
            );
            $emailStmt->execute([':location' => $foLocation]);
            $foUsers = $emailStmt->fetchAll(PDO::FETCH_ASSOC);

            if (!empty($foUsers)) {
                require_once __DIR__ . '/../../inc/mail_config.php';
                require_once __DIR__ . '/../../../phpmailer/PHPMailer.php';
                require_once __DIR__ . '/../../../phpmailer/SMTP.php';
                require_once __DIR__ . '/../../../phpmailer/Exception.php';

                $mail = new PHPMailer\PHPMailer\PHPMailer();
                $mail->isSMTP();
                $mail->Host       = SMTP_HOST;
                $mail->SMTPAuth   = true;
                $mail->Username   = SMTP_USERNAME;
                $mail->Password   = SMTP_PASSWORD;
                $mail->SMTPSecure = 'tls';
                $mail->Port       = SMTP_PORT;
                $mail->setFrom(MAIL_FROM, MAIL_FROM_NAME);
                $mail->CharSet    = 'UTF-8';

                foreach ($foUsers as $u) {
                    $mail->addAddress($u['email'], $u['name'] ?? '');
                }

                $decision        = 'REVERTED';
                $participantName = trim($req['participant_name'] ?? '');
                $trainingName    = htmlspecialchars($req['training_name'] ?? '', ENT_QUOTES);
                $hrRemarks       = htmlspecialchars($reviewRemarks, ENT_QUOTES);

                $mail->Subject = "Cancellation Reverted — {$participantName}";
                $mail->isHTML(true);
                $mail->Body = "
                    <p>Dear Field Office Team,</p>
                    <p>The approved cancellation request for the following participant has been <strong>{$decision}</strong> — their registration has been reinstated:</p>
                    <table cellpadding='6' cellspacing='0' style='border-collapse:collapse;'>
                        <tr><td><strong>Participant:</strong></td><td>{$participantName}</td></tr>
                        <tr><td><strong>Training:</strong></td><td>{$trainingName}</td></tr>
                        <tr><td><strong>Decision:</strong></td><td>{$decision}</td></tr>
                        <tr><td><strong>HRD Remarks:</strong></td><td>{$hrRemarks}</td></tr>
                        <tr><td><strong>Reviewed by:</strong></td><td>" . htmlspecialchars($reviewedBy, ENT_QUOTES) . "</td></tr>
                    </table>
                    <p>This is an automated notification from the Online Training Registration System.</p>";
                $mail->AltBody = "The cancellation for {$participantName} ({$trainingName}) has been {$decision}. HRD Remarks: {$hrRemarks}";

                $mail->send();
            }
        }
    } catch (\Exception $mailEx) {
        error_log('[revert_cancellation] Email notification failed: ' . $mailEx->getMessage());
    }

    otrsAuditLog($conn, 'cancellation_reverted', 'cancellation_request', $requestId,
        (int)$req['training_id'],
        $req['participant_name'] ?? null,
        json_encode(['training' => $req['training_name'] ?? '', 'remarks' => $reviewRemarks]),
        $reviewedBy, $_SERVER['REMOTE_ADDR'] ?? null
    );

    echo json_encode(['status' => 'success', 'message' => 'Cancellation reverted. Participant registration has been reinstated.']);

} catch (PDOException $ex) {
    if ($conn->inTransaction()) $conn->rollBack();
    error_log('[revert_cancellation] ' . $ex->getMessage());
    echo json_encode([
        'status'  => 'error',
        'message' => 'An unexpected error occurred while reverting this request.',
    ]);
}

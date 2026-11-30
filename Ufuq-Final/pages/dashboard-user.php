<?php


require __DIR__ . '/bootstrap.php';
require __DIR__ . '/user-layout.php';
require __DIR__ . '/auth.php';
// Load shared lists used across the platform.
require_once __DIR__ . '/../includes/lists.php';
require_once __DIR__ . '/../includes/recommendations.php';
require_once __DIR__ . '/../includes/lookup_manager.php';
require_once __DIR__ . '/../includes/confirm-modal.php';

$uid = require_user();

/* Allowed values (must match the CHECK constraints in the database) */
const PROFILE_DEGREES      = ['High School', 'Diploma', "Bachelor's Degree", "Master's Degree", 'Doctoral Degree'];

const PROFILE_PHONE_USER = '/^05[0-9]{8}$/';
const PROFILE_MAX_NAME   = 30;

function profile_escape($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function profile_redirect(): void
{
    recommender_reload();   // the profile changed: the recommender reads it again now
    header('Location: dashboard-user.php');
    exit;
}

function profile_age(?string $dob): string
{
    if (!$dob) return '—';
    try {
        return (string)(new DateTime($dob))->diff(new DateTime())->y;
    } catch (Exception $e) {
        return '—';
    }
}

function profile_date(?string $date): string
{
    if (!$date) return '—';
    try {
        return (new DateTime($date))->format('M j, Y');
    } catch (Exception $e) {
        return $date;
    }
}

function profile_gender_label(?string $g): string
{
    return $g === 'M' ? 'Male' : ($g === 'F' ? 'Female' : '—');
}

function profile_duration(?string $start, ?string $end): string
{
    if (!$start) return '';
    try {
        $d = (new DateTime($start))->diff($end ? new DateTime($end) : new DateTime('today'));
        if ($d->y > 0) return $d->y . ' year(s)';
        if ($d->m > 0) return $d->m . ' month(s)';
        return 'Less than a month';
    } catch (Exception $e) {
        return '';
    }
}

function profile_valid_date(string $value): ?DateTime
{
    $d = DateTime::createFromFormat('!Y-m-d', $value);
    $errors = DateTime::getLastErrors();
    if (!$d || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) return null;
    return $d->format('Y-m-d') === $value ? $d : null;
}

function profile_flash(string $type, string $message): void
{
    $_SESSION['profile_flash'] = ['type' => $type, 'message' => $message];
}

/* Load profile (user + member) */
$stmt = $pdo->prepare(
    'SELECT u.*, m.Email
     FROM `user` u
     JOIN member m ON m.MemberID = u.UserID
     WHERE u.UserID = ?
     LIMIT 1'
);
$stmt->execute([$uid]);
$me = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$me) {
    http_response_code(404);
    exit('User profile was not found.');
}

/* Handle profile updates */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
     csrf_check(); 
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'contact') {
            $phone  = trim($_POST['Phone'] ?? '');
            $email  = trim($_POST['Email'] ?? '');
            $dob    = trim($_POST['DateOfBirth'] ?? '');
            $gender = $_POST['Gender'] ?? '';

            if ($phone === '')  throw new FieldError('contactForm', 'Phone', 'This field is required.');
            if ($email === '')  throw new FieldError('contactForm', 'Email', 'This field is required.');
            if ($dob === '')    throw new FieldError('contactForm', 'DateOfBirth', 'This field is required.');
            if ($gender === '') throw new FieldError('contactForm', 'Gender', 'This field is required.');

            if (strlen($phone) > 10 || !preg_match(PROFILE_PHONE_USER, $phone)) {
                throw new FieldError('contactForm', 'Phone', 'Phone number must start with 05 and be 10 digits (e.g. 05XXXXXXXX).');
            }
            if (strlen($email) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new FieldError('contactForm', 'Email', 'Please enter a valid email address.');
            }
            if (!in_array($gender, ['M', 'F'], true)) {
                throw new FieldError('contactForm', 'Gender', 'Please select your gender.');
            }

            $birthDate = profile_valid_date($dob);
            $today = new DateTime('today');
            if (
                !$birthDate ||
                $birthDate > $today ||
                (int)$birthDate->diff($today)->y < 15 ||
                (int)$birthDate->diff($today)->y > 100
            ) {
                throw new FieldError('contactForm', 'DateOfBirth', 'Date of birth must correspond to an age between 15 and 100.');
            }

            $stmt = $pdo->prepare('SELECT MemberID FROM member WHERE Email = ? AND MemberID <> ? LIMIT 1');
            $stmt->execute([$email, $uid]);
            if ($stmt->fetchColumn()) {
                throw new FieldError('contactForm', 'Email', 'Email already registered');
            }

            $pdo->beginTransaction();
            // Age is recalculated automatically by the database trigger (trg_user_age_update)
            $stmt = $pdo->prepare('UPDATE `user` SET Phone = ?, DateOfBirth = ?, Gender = ? WHERE UserID = ?');
            $stmt->execute([$phone, $dob, $gender, $uid]);

            $stmt = $pdo->prepare('UPDATE member SET Email = ? WHERE MemberID = ?');
            $stmt->execute([$email, $uid]);
            $pdo->commit();
            profile_flash('success', 'Contact information updated successfully.');
            profile_redirect();
        }

        /* Change password: current password, then the new password (own section). */
        if ($action === 'change_password') {
            $current = (string)($_POST['current_password'] ?? '');
            $new = (string)($_POST['new_password'] ?? '');

            if ($current === '') throw new FieldError('passwordForm', 'current_password', 'This field is required.');
            if ($new === '') throw new FieldError('passwordForm', 'new_password', 'This field is required.');

            $stmt = $pdo->prepare('SELECT Password FROM member WHERE MemberID = ?');
            $stmt->execute([$uid]);
            if (!password_verify($current, (string)$stmt->fetchColumn())) throw new FieldError('passwordForm', 'current_password', 'Current password is incorrect.');
            if (!is_strong_password($new)) throw new FieldError('passwordForm', 'new_password', PW_MSG);
            if ($new === $current) throw new FieldError('passwordForm', 'new_password', 'New password must be different from the current password.');

            $stmt = $pdo->prepare('UPDATE member SET Password = ? WHERE MemberID = ?');
            $stmt->execute([password_hash($new, PASSWORD_DEFAULT), $uid]);
            session_stamp_save($pdo, $uid);   // keep THIS browser logged in; other browsers are logged out
            send_password_changed_email($pdo, $uid);
            profile_flash('success', 'Password changed successfully.');
            profile_redirect();
        }

        if ($action === 'name') {
            $firstName = preg_replace('/\s+/u', ' ', trim($_POST['FirstName'] ?? ''));
            $lastName  = preg_replace('/\s+/u', ' ', trim($_POST['LastName'] ?? ''));
            if ($firstName === '') throw new FieldError('nameForm', 'FirstName', 'This field is required.');
            if ($lastName === '')  throw new FieldError('nameForm', 'LastName', 'This field is required.');
            if (mb_strlen($firstName) > PROFILE_MAX_NAME) {
                throw new FieldError('nameForm', 'FirstName', 'Maximum ' . PROFILE_MAX_NAME . ' characters.');}
            if (mb_strlen($lastName) > PROFILE_MAX_NAME) {
                throw new FieldError('nameForm', 'LastName', 'Maximum ' . PROFILE_MAX_NAME . ' characters.');}
            if (!preg_match('/^[\p{L}\s\'-]+$/u', $firstName)) {
                throw new FieldError('nameForm', 'FirstName', 'Please use letters only.');}
            if (!preg_match('/^[\p{L}\s\'-]+$/u', $lastName)) {
                throw new FieldError('nameForm', 'LastName', 'Please use letters only.');}

            $stmt = $pdo->prepare('UPDATE `user` SET FirstName = ?, LastName = ? WHERE UserID = ?');
            $stmt->execute([$firstName, $lastName, $uid]);
            profile_flash('success', 'Name updated successfully.');
            profile_redirect();
        }

        /* Educational status (user.EducationalStatus) */
        if ($action === 'education') {
            $status = trim($_POST['EducationalStatus'] ?? '');
            if (!in_array($status, EDU_STATUSES, true)) {
                throw new FieldError('educationForm', 'EducationalStatus', 'Please select a valid educational status.');
            }
            $stmt = $pdo->prepare('UPDATE `user` SET EducationalStatus = ? WHERE UserID = ?');
            $stmt->execute([$status, $uid]);
            profile_flash('success', 'Educational status updated successfully.');
            profile_redirect();
        }

        /* Studies (userstudy table) */
        if ($action === 'add_study') {
            $field = trim($_POST['FieldOfStudy'] ?? '');
            $degree = trim($_POST['DegreeLevel'] ?? '');
            $university = trim($_POST['UniversityName'] ?? '');
            $year = (int)($_POST['GraduationYear'] ?? 0);

            if ($degree === '') throw new FieldError('studyForm', 'StudyDegree', 'This field is required.');
            if ($field === '') throw new FieldError('studyForm', 'StudyField', 'This field is required.');
            if ($university === '') throw new FieldError('studyForm', 'UniversityName', 'This field is required.');
            if (mb_strlen($university) > 100) {
                throw new FieldError('studyForm', 'UniversityName', 'University name must be 100 characters or fewer.');
            }
            if (!in_array($field, FIELDS, true)) {
                throw new FieldError('studyForm', 'StudyField', 'Please select a valid field of study.');
            }

             /* "Other": the user types their own field of study */
            if ($field === 'Other') {
                $other = trim($_POST['FieldOther'] ?? '');
                if ($other === '') throw new FieldError('studyForm', 'StudyFieldOther', 'Please enter your field of study.');
                if (mb_strlen($other) > 100) {
                    throw new FieldError('studyForm', 'StudyFieldOther', 'Field of study must be 100 characters or fewer.');
                }
                $field = $other;
            }


            if (!in_array($degree, PROFILE_DEGREES, true)) {
                throw new FieldError('studyForm', 'StudyDegree', 'Please select a valid degree level.');
            }
            if ($year < 1900 || $year > 2100) {
                throw new FieldError('studyForm', 'GraduationYear', 'Please enter a valid graduation year.');
            }

            $stmt = $pdo->prepare(
                'INSERT INTO userstudy (UserID, FieldOfStudy, DegreeLevel, UniversityName, GraduationYear)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $stmt->execute([$uid, $field, $degree, $university, $year]);
            profile_flash('success', 'Study added successfully.');
            profile_redirect();
        }

        if ($action === 'delete_study') {
            $fieldId = (int)($_POST['FieldID'] ?? 0);

            $countStmt = $pdo->prepare('SELECT COUNT(*) FROM userstudy WHERE UserID = ?');
            $countStmt->execute([$uid]);
            if ((int)$countStmt->fetchColumn() <= 1) {
                throw new RuntimeException('You must keep at least one study on your profile.');
            }

            $stmt = $pdo->prepare('DELETE FROM userstudy WHERE FieldID = ? AND UserID = ?');
            $stmt->execute([$fieldId, $uid]);
            profile_flash('success', 'Study removed from your profile.');
            profile_redirect();
        }

        if ($action === 'skills') {
            $skillIds = $_POST['Skills'] ?? [];
            $skillsOther = $_POST['SkillsOther'] ?? [];
            if (!is_array($skillIds) || !is_array($skillsOther)) {
                throw new FieldError('skillsForm', 'Skills', 'Invalid skills list.');}
            if (count($skillIds) > 50 || count($skillsOther) > 30) {
                throw new FieldError('skillsForm', 'Skills', 'Too many skills were submitted.');}
            $validIds = [];
            foreach ($skillIds as $skillId) {
                if (!is_string($skillId) || !ctype_digit($skillId)) {
                    throw new FieldError('skillsForm', 'Skills', 'Invalid skill selection.'); }
                $validIds[] = lookup_resolve_choice( $pdo, 'skill', $skillId);}
            $pdo->beginTransaction();
            $newSkillIds = lookup_resolve_names($pdo,'skill', $skillsOther,30);
            $allSkillIds = array_values(array_unique(array_merge( $validIds,$newSkillIds)));
            
            $pdo->prepare(
                'DELETE FROM userskill WHERE UserID = ?'
            )->execute([$uid]);
            $insert = $pdo->prepare(
                'INSERT IGNORE INTO userskill (UserID, SkillID)
                VALUES (?, ?)');
            foreach ($allSkillIds as $skillId) {
                $insert->execute([$uid, $skillId]);}
            $pdo->commit();
            profile_flash('success', 'Skills updated successfully.');
            profile_redirect();
        }

        if ($action === 'picture') {
            if (empty($_FILES['ProfilePicture']) || $_FILES['ProfilePicture']['error'] !== UPLOAD_ERR_OK) {
                throw new FieldError('pictureForm', 'pictureInput', 'Please choose a profile picture.');
            }
            $file = $_FILES['ProfilePicture'];
            if ($file['size'] > 5 * 1024 * 1024) {
                throw new FieldError('pictureForm', 'pictureInput', 'The image must be smaller than 5 MB.');
            }
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = $finfo->file($file['tmp_name']);
            $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png'];
            if (!isset($allowed[$mime])) {
                throw new FieldError('pictureForm', 'pictureInput', 'Please upload a PNG, JPG or JPEG image.');
            }

            $uploadDir = dirname(__DIR__) . '/uploads/profile-pictures/';
            if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
                throw new RuntimeException('Unable to create the profile picture folder.');
            }
            $filename = 'user_' . $uid . '_' . bin2hex(random_bytes(8)) . '.' . $allowed[$mime];
            if (!move_uploaded_file($file['tmp_name'], $uploadDir . $filename)) {
                throw new RuntimeException('Unable to save the profile picture.');
            }
            $relativePath = 'uploads/profile-pictures/' . $filename;
            $stmt = $pdo->prepare('UPDATE `user` SET ProfilePicture = ? WHERE UserID = ?');
            $stmt->execute([$relativePath, $uid]);
            profile_flash('success', 'Profile picture updated successfully.');
            profile_redirect();
        }

        /* Experience: `experience` is a lookup table; the details live in `userexperience` */
        if ($action === 'add_experience') {
            $experienceChoice = trim((string)($_POST['ExperienceID'] ?? ''));
            $experienceOther = trim((string)($_POST['ExperienceOther'] ?? ''));
            $jobTitle = trim($_POST['JobTitle'] ?? '');
            $organization = trim($_POST['Organization'] ?? '');
            $startDate = trim($_POST['StartDate'] ?? '');
            $endDate = trim($_POST['EndDate'] ?? '');
            if ($experienceChoice === '') {
                throw new FieldError('experienceForm', 'ExperienceID', 'This field is required.'); }
            if ($jobTitle === '') {
                throw new FieldError('experienceForm', 'JobTitle', 'This field is required.');}
            if ($organization === '') {
                throw new FieldError('experienceForm', 'Organization', 'This field is required.'); }
            if ($startDate === '') {
                throw new FieldError('experienceForm', 'StartDate', 'This field is required.'); }
            if (mb_strlen($jobTitle) > 50) {
                throw new FieldError('experienceForm', 'JobTitle', 'Job title must be 50 characters or fewer.'); }
            if (mb_strlen($organization) > 100) {
                throw new FieldError('experienceForm', 'Organization', 'Organization must be 100 characters or fewer.');}
            if ($experienceChoice === '__other__') {
                try {
                    lookup_clean_name('experience', $experienceOther);
                } catch (Throwable $ex) {
                    throw new FieldError('experienceForm', 'ExperienceOther', $ex->getMessage());  } }
            $start = profile_valid_date($startDate);
            $end = $endDate !== '' ? profile_valid_date($endDate) : null;
            if (!$start || ($endDate !== '' && !$end)) {
                throw new FieldError('experienceForm', 'StartDate', 'Please enter valid experience dates.');}
            if ($end && $end < $start) {
                throw new FieldError('experienceForm', 'EndDate', 'End date cannot be earlier than start date.'); }
            /* Resolve the selected type or add the custom value. */
            $pdo->beginTransaction();
            if ($experienceChoice === '__other__') {
                $experienceId = lookup_resolve_name(
                    $pdo,
                    'experience',
                    $experienceOther );
            } else {
                $experienceId = lookup_resolve_choice(
                    $pdo,
                    'experience',
                    $experienceChoice ); }
            $stmt = $pdo->prepare('SELECT 1 FROM experience WHERE ExperienceID = ?');
            $stmt->execute([$experienceId]);
            if (!$stmt->fetchColumn()) {
                throw new FieldError('experienceForm', 'ExperienceID', 'Please select a valid experience type.'); }

            // Duration is a generated column in the database, so it is not inserted
            $stmt = $pdo->prepare(
                'INSERT INTO userexperience (UserID, ExperienceID, JobTitle, Organization, StartDate, EndDate)
                 VALUES (?, ?, ?, ?, ?, ?)' );
            $stmt->execute([$uid, $experienceId, $jobTitle, $organization, $startDate, $endDate !== '' ? $endDate : null]);
            $pdo->commit();
            profile_flash('success', 'Experience added successfully.');
            profile_redirect();
        }

        /* Qualifications: `qualification` is a lookup table; the details live in `userqualification` */
        if ($action === 'add_qualification') {
            $qualificationChoice = trim((string)($_POST['QualificationID'] ?? ''));
            $qualificationOther = trim((string)($_POST['QualificationOther'] ?? ''));
            $institution = trim($_POST['Institution'] ?? '');
            $year = (int)($_POST['YearObtained'] ?? 0);
            $durationRaw = trim($_POST['Duration'] ?? '');
            if ($qualificationChoice === '') {
                throw new FieldError('qualificationForm', 'QualificationID', 'This field is required.'); }
            if ($qualificationChoice === '__other__') {
                try {
                    lookup_clean_name('qualification', $qualificationOther);
                } catch (Throwable $ex) {
                    throw new FieldError('qualificationForm', 'QualificationOther', $ex->getMessage());  } }
            if ($institution === '') {
                throw new FieldError('qualificationForm', 'Institution', 'This field is required.'); }
            if (mb_strlen($institution) > 100) {
                throw new FieldError('qualificationForm', 'Institution', 'Institution must be 100 characters or fewer.'); }
            if ($year < 1900 || $year > (int)date('Y')) {
                throw new FieldError('qualificationForm', 'YearObtained', 'Please enter a valid year obtained.'); }
            $duration = null;
            if ($durationRaw !== '') {
                $duration = (int)$durationRaw;
                if ($duration < 1 || $duration > 120) {
                    throw new FieldError('qualificationForm', 'Duration', 'Duration must be between 1 and 120 months.'); } }

            $pdo->beginTransaction();
            if ($qualificationChoice === '__other__') {
                $qualificationId = lookup_resolve_name($pdo, 'qualification', $qualificationOther );
            } else {
                $qualificationId = lookup_resolve_choice( $pdo, 'qualification', $qualificationChoice); }

            $stmt = $pdo->prepare('SELECT 1 FROM qualification WHERE QualificationID = ?');
            $stmt->execute([$qualificationId]);
            if (!$stmt->fetchColumn()) {
                throw new FieldError('qualificationForm', 'QualificationID', 'Please select a valid qualification.');
            }

            

            $stmt = $pdo->prepare(
                'INSERT INTO userqualification (UserID, QualificationID, Institution, YearObtained, Duration)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $stmt->execute([$uid, $qualificationId, $institution, $year, $duration]);
            $pdo->commit();
            profile_flash('success', 'Qualification added successfully.');
            profile_redirect();
        }


        /* Edit an experience (the type can be changed too; the same type may be used more than once) */
        if ($action === 'edit_experience') {
            $recordId = (int)($_POST['UserExperienceID'] ?? 0);
            $experienceChoice = trim((string)($_POST['ExperienceID'] ?? ''));
            $experienceOther = trim((string)($_POST['ExperienceOther'] ?? ''));
            $jobTitle = trim($_POST['JobTitle'] ?? '');
            $organization = trim($_POST['Organization'] ?? '');
            $startDate = trim($_POST['StartDate'] ?? '');
            $endDate = trim($_POST['EndDate'] ?? '');
            if ($experienceChoice === '') {
                throw new FieldError('experienceForm', 'ExperienceID', 'This field is required.');  }
            if ($jobTitle === '') {
                throw new FieldError('experienceForm', 'JobTitle', 'This field is required.'); }
            if ($organization === '') {
                throw new FieldError('experienceForm', 'Organization', 'This field is required.'); }
            if ($startDate === '') {
                throw new FieldError('experienceForm', 'StartDate', 'This field is required.'); }
            if (mb_strlen($jobTitle) > 50) {
                throw new FieldError('experienceForm', 'JobTitle', 'Job title must be 50 characters or fewer.'); }
            if (mb_strlen($organization) > 100) {
                throw new FieldError('experienceForm', 'Organization', 'Organization must be 100 characters or fewer.'); }
            if ($experienceChoice === '__other__') {
                try {
                    lookup_clean_name('experience', $experienceOther);
                } catch (Throwable $ex) {
                    throw new FieldError('experienceForm', 'ExperienceOther', $ex->getMessage()); } }
            $start = profile_valid_date($startDate);
            $end = $endDate !== '' ? profile_valid_date($endDate) : null;
            if (!$start || ($endDate !== '' && !$end)) {
                throw new FieldError('experienceForm', 'StartDate', 'Please enter valid experience dates.');}
            if ($end && $end < $start) {
                throw new FieldError('experienceForm', 'EndDate', 'End date cannot be earlier than start date.'); }
            /* Resolve the selected type or add the custom value. */
            $pdo->beginTransaction();
            if ($experienceChoice === '__other__') {
                $experienceId = lookup_resolve_name( $pdo, 'experience',  $experienceOther);
            } else {
                $experienceId = lookup_resolve_choice($pdo,'experience',$experienceChoice ); }

            /* The record must belong to this user. */
            $stmt = $pdo->prepare('SELECT 1 FROM userexperience WHERE UserID = ? AND UserExperienceID = ?');
            $stmt->execute([$uid, $recordId]);
            if (!$stmt->fetchColumn()) {
                throw new RuntimeException('This experience was not found on your profile.');
            }

            $stmt = $pdo->prepare('SELECT 1 FROM experience WHERE ExperienceID = ?');
            $stmt->execute([$experienceId]);
            if (!$stmt->fetchColumn()) {
                throw new FieldError('editExperienceForm', 'EditExperienceID', 'Please select a valid experience type.');
            }

            // Duration is a generated column in the database, so it is not updated
            $stmt = $pdo->prepare(
                'UPDATE userexperience SET ExperienceID = ?, JobTitle = ?, Organization = ?, StartDate = ?, EndDate = ?
                 WHERE UserID = ? AND UserExperienceID = ?'
            );
            $stmt->execute([$experienceId, $jobTitle, $organization, $startDate, $endDate !== '' ? $endDate : null, $uid, $recordId]);
            $pdo->commit();
            profile_flash('success', 'Experience updated successfully.');
            profile_redirect();
        }

        /* Edit a qualification (the qualification can be changed too; the same one may be used more than once) */
        if ($action === 'edit_qualification') {
            $recordId = (int)($_POST['UserQualificationID'] ?? 0);
            $qualificationChoice = trim((string)($_POST['QualificationID'] ?? ''));
            $qualificationOther = trim((string)($_POST['QualificationOther'] ?? ''));
            $institution = trim($_POST['Institution'] ?? '');
            $year = (int)($_POST['YearObtained'] ?? 0);
            $durationRaw = trim($_POST['Duration'] ?? '');
            if ($qualificationChoice === '') {
                throw new FieldError('qualificationForm', 'QualificationID', 'This field is required.');}
            if ($qualificationChoice === '__other__') {
                try {
                    lookup_clean_name('qualification', $qualificationOther);
                } catch (Throwable $ex) {
                    throw new FieldError('qualificationForm', 'QualificationOther', $ex->getMessage()); }}
            if ($institution === '') {
                throw new FieldError('qualificationForm', 'Institution', 'This field is required.');}
            if (mb_strlen($institution) > 100) {
                throw new FieldError('qualificationForm', 'Institution', 'Institution must be 100 characters or fewer.');}
            if ($year < 1900 || $year > (int)date('Y')) {
                throw new FieldError('qualificationForm', 'YearObtained', 'Please enter a valid year obtained.');}
            $duration = null;
            if ($durationRaw !== '') {
                $duration = (int)$durationRaw;
                if ($duration < 1 || $duration > 120) {
                    throw new FieldError('qualificationForm', 'Duration', 'Duration must be between 1 and 120 months.');}}

            $pdo->beginTransaction();
            if ($qualificationChoice === '__other__') {
                $qualificationId = lookup_resolve_name( $pdo, 'qualification', $qualificationOther);
            } else {
                $qualificationId = lookup_resolve_choice($pdo,'qualification', $qualificationChoice);}

            /* The record must belong to this user. */
            $stmt = $pdo->prepare('SELECT 1 FROM userqualification WHERE UserID = ? AND UserQualificationID = ?');
            $stmt->execute([$uid, $recordId]);
            if (!$stmt->fetchColumn()) {
                throw new RuntimeException('This qualification was not found on your profile.');
            }

            $stmt = $pdo->prepare('SELECT 1 FROM qualification WHERE QualificationID = ?');
            $stmt->execute([$qualificationId]);
            if (!$stmt->fetchColumn()) {
                throw new FieldError('editQualificationForm', 'EditQualificationID', 'Please select a valid qualification.');
            }

            $stmt = $pdo->prepare(
                'UPDATE userqualification SET QualificationID = ?, Institution = ?, YearObtained = ?, Duration = ?
                 WHERE UserID = ? AND UserQualificationID = ?'
            );
            $stmt->execute([$qualificationId, $institution, $year, $duration, $uid, $recordId]);
            $pdo->commit();
            profile_flash('success', 'Qualification updated successfully.');
            profile_redirect();
        }


        if ($action === 'delete_experience') {
            $recordId = (int)($_POST['UserExperienceID'] ?? 0);
            $stmt = $pdo->prepare('DELETE FROM userexperience WHERE UserID = ? AND UserExperienceID = ?');
            $stmt->execute([$uid, $recordId]);
            profile_flash('success', 'Experience removed from your profile.');
            profile_redirect();
        }

        if ($action === 'delete_qualification') {
            $recordId = (int)($_POST['UserQualificationID'] ?? 0);
            $stmt = $pdo->prepare('DELETE FROM userqualification WHERE UserID = ? AND UserQualificationID = ?');
            $stmt->execute([$uid, $recordId]);
            profile_flash('success', 'Qualification removed from your profile.');
            profile_redirect();
        }

        throw new RuntimeException('Invalid request.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        profile_flash('error', $e instanceof PDOException
            ? 'Unable to save your changes. Please check the information and try again.'
            : $e->getMessage());
        if ($e instanceof FieldError) {
            /* Shown under the field; the form reopens with what the user typed (no passwords). */
            $old = array_filter($_POST, fn($v, $k) => is_string($v) && !in_array($k, ['action', 'current_password', 'new_password'], true), ARRAY_FILTER_USE_BOTH);
            $_SESSION['profile_flash'] += ['form' => $e->form, 'field' => $e->field, 'old' => $old];
        }
        profile_redirect();
    }
}

/* Refresh profile after updates */
$stmt = $pdo->prepare('SELECT u.*, m.Email FROM `user` u JOIN member m ON m.MemberID = u.UserID WHERE u.UserID = ? LIMIT 1');
$stmt->execute([$uid]);
$me = $stmt->fetch(PDO::FETCH_ASSOC);

/* Read studies */
$stmt = $pdo->prepare('SELECT * FROM userstudy WHERE UserID = ? ORDER BY GraduationYear DESC, FieldID DESC');
$stmt->execute([$uid]);
$studies = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* Read experience records */
$stmt = $pdo->prepare(
    'SELECT ue.UserExperienceID, ue.ExperienceID, ue.JobTitle, ue.Organization, ue.StartDate, ue.EndDate, e.ExperienceName
     FROM userexperience ue
     JOIN experience e ON e.ExperienceID = ue.ExperienceID
     WHERE ue.UserID = ? ORDER BY ue.StartDate DESC'
);
$stmt->execute([$uid]);
$experiences = $stmt->fetchAll(PDO::FETCH_ASSOC);
$usedExperienceIds = array_map('intval', array_column($experiences, 'ExperienceID'));

$allExperienceTypes = $pdo->query('SELECT ExperienceID, ExperienceName FROM experience ORDER BY ExperienceName')->fetchAll(PDO::FETCH_ASSOC);
$experienceOptions = $allExperienceTypes; // the same type can be added more than once

/* Read qualifications */
$stmt = $pdo->prepare(
    'SELECT uq.UserQualificationID, uq.QualificationID, uq.Institution, uq.YearObtained, uq.Duration, q.QualificationName
     FROM userqualification uq
     JOIN qualification q ON q.QualificationID = uq.QualificationID
     WHERE uq.UserID = ? ORDER BY uq.YearObtained DESC'
);
$stmt->execute([$uid]);
$qualifications = $stmt->fetchAll(PDO::FETCH_ASSOC);
$usedQualificationIds = array_map('intval', array_column($qualifications, 'QualificationID'));

$allQualificationTypes = $pdo->query('SELECT QualificationID, QualificationName FROM qualification ORDER BY QualificationName')->fetchAll(PDO::FETCH_ASSOC);
$qualificationOptions = $allQualificationTypes; // the same qualification can be added more than once

/* Skills */
$skills = $pdo->query('SELECT SkillID, SkillName FROM skill ORDER BY SkillName')->fetchAll(PDO::FETCH_ASSOC);
$stmt = $pdo->prepare('SELECT s.SkillID FROM userskill us JOIN skill s ON s.SkillID = us.SkillID WHERE us.UserID = ?');
$stmt->execute([$uid]);
$selectedSkills = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

$flash = $_SESSION['profile_flash'] ?? null;
unset($_SESSION['profile_flash']);

/* Error that belongs to one field: shown under the field instead of at the top. */
$fieldError = null;
if ($flash && ($flash['type'] ?? '') === 'error' && !empty($flash['field'])) {
    $fieldError = ['form' => $flash['form'], 'field' => $flash['field'], 'message' => $flash['message'], 'old' => $flash['old'] ?? []];
    $flash = null;
}

$fullName = trim(($me['FirstName'] ?? '') . ' ' . ($me['LastName'] ?? ''));
$firstInitial = mb_substr($me['FirstName'] ?? '', 0, 1);
$lastInitial = mb_substr($me['LastName'] ?? '', 0, 1);

/* Main field of study = most recent study record */
$mainField = $studies[0]['FieldOfStudy'] ?? '';

$extraCss = '../css/dashboard-user.css';
user_header($me, 'My Profile', '');
?>



<div class="profile-dashboard">
    <section class="profile-hero">
        <div class="container profile-hero-inner">
            <div>
                <div class="welcome-label"><span>✦</span><span>Ufuq User Profile</span></div>
                <h1>Welcome back, <?= profile_escape($me['FirstName'] ?? 'User') ?>!</h1>
                <p>Manage your personal information, education, experience, and skills.</p>
            </div>
            <div class="hero-icon" aria-hidden="true">✦</div>
        </div>
    </section>

    <div class="container profile-content">
        <?php if ($flash && ($flash['type'] ?? '') === 'success'): ?>
            <div class="ufuq-toast" id="successToast" role="status" aria-live="polite">
                <span class="ufuq-toast-icon" aria-hidden="true">✓</span>
                <span><?= profile_escape($flash['message'] ?? '') ?></span>
                <button type="button" class="ufuq-toast-close" aria-label="Close">&times;</button>
            </div>
        <?php elseif ($flash): ?>
            <div class="profile-alert <?= ($flash['type'] ?? '') === 'success' ? 'success' : 'error' ?>" role="status">
                <span aria-hidden="true"><?= ($flash['type'] ?? '') === 'success' ? '✓' : '!' ?></span>
                <span><?= profile_escape($flash['message'] ?? '') ?></span>
            </div>
        <?php endif; ?>

        <section class="profile-identity">
            <div class="profile-avatar-wrap">
                <div class="profile-avatar">
                    <?php if (!empty($me['ProfilePicture'])): ?>
                        <img src="../<?= profile_escape(ltrim($me['ProfilePicture'], '/')) ?>" alt="Profile picture">
                    <?php else: ?>
                        <?php
                        /* No uploaded picture: same default avatar as the header (by gender), otherwise initials. */
                        $avatarGender = strtoupper(substr((string)($me['Gender'] ?? ''), 0, 1));
                        $defaultAvatar = $avatarGender === 'M' ? 'default-avatar-male.png' : ($avatarGender === 'F' ? 'default-avatar-female.png' : '');
                        ?>
                        <?php if ($defaultAvatar !== ''): ?>
                            <img src="../images-website/<?= profile_escape($defaultAvatar) ?>" alt="Profile picture">
                        <?php else: ?>
                            <?= profile_escape(mb_strtoupper($firstInitial . $lastInitial)) ?>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
                <button type="button" class="profile-avatar-upload" title="Change profile picture" aria-label="Change profile picture" onclick="document.getElementById('pictureInput').click()">
                    <?= icon('upload', 15) ?>
                </button>
            </div>
            <div class="profile-identity-details">
                <div class="profile-name-row">
                    <h2><?= profile_escape($fullName) ?></h2>
                    <button type="button" class="icon-btn" onclick="toggleProfileForm('nameForm')"><?= icon('edit', 14) ?> Edit</button>
                </div>
                <div class="profile-subtitle"><?= profile_escape($mainField ?: 'Field of study not specified') ?></div>
                <div class="profile-meta">
                    <?= profile_escape($me['EducationalStatus'] ?: 'Educational status not specified') ?>
                    · <?= profile_escape(profile_age($me['DateOfBirth'] ?? null)) ?> years old
                    <?php if (!empty($me['Gender'])): ?> · <?= profile_escape(profile_gender_label($me['Gender'])) ?><?php endif; ?>
                </div>
            </div>
        </section>

        <section class="profile-section profile-hidden" id="pictureForm">
            <div class="profile-section-header"><h2>Change Profile Picture</h2></div>
            <form id="pictureInputForm" method="post" enctype="multipart/form-data" class="profile-form" data-validate>
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="picture">
                <input type="file" id="pictureInput" name="ProfilePicture" accept=".png,.jpg,.jpeg,image/png,image/jpeg" class="profile-hidden" required onchange="previewImage(this, 'pictureForm')">
                <p class="profile-empty">Selected image: <strong data-file-name></strong></p>
                <div class="profile-form-actions">
                    <button class="btn btn-primary btn-sm" type="submit">Save Changes</button>
                    <button class="btn btn-ghost btn-sm" type="button" onclick="cancelImage('pictureInput', 'pictureForm')">Cancel</button>
                </div>
            </form>
        </section>

        <section class="profile-section profile-hidden" id="nameForm">
            <div class="profile-section-header"><h2>Edit Name</h2></div>
            <form method="post" class="profile-form" data-validate>
                <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="name">
                <div class="profile-view-grid">
                    <div class="form-group">
                        <label class="form-label" for="FirstName">First Name</label>
                        <input class="form-control" id="FirstName" name="FirstName" data-check="name" required maxlength="30" value="<?= profile_escape($me['FirstName']) ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="LastName">Last Name</label>
                        <input class="form-control" id="LastName" name="LastName" data-check="name" required maxlength="30" value="<?= profile_escape($me['LastName']) ?>">
                    </div>
                </div>
                <div class="profile-form-actions">
                    <button class="btn btn-primary btn-sm" type="submit">Save Changes</button>
                    <button class="btn btn-ghost btn-sm" type="button" onclick="toggleProfileForm('nameForm')">Cancel</button>
                </div>
            </form>
        </section>

        <section class="profile-section">
            <div class="profile-section-header">
                <h2>Contact Information</h2>
                <button type="button" class="icon-btn" onclick="toggleProfileForm('contactForm')"><?= icon('edit', 14) ?> Edit</button>
            </div>
            <div class="profile-view-grid" id="contactView">
                <div class="profile-field"><div class="profile-field-label">Phone Number</div><div class="profile-field-value"><?= profile_escape($me['Phone'] ?: '—') ?></div></div>
                <div class="profile-field"><div class="profile-field-label">Email Address</div><div class="profile-field-value"><?= profile_escape($me['Email'] ?: '—') ?></div></div>
                <div class="profile-field"><div class="profile-field-label">Date of Birth</div><div class="profile-field-value"><?= profile_escape(profile_date($me['DateOfBirth'] ?? null)) ?></div></div>
                <div class="profile-field"><div class="profile-field-label">Age</div><div class="profile-field-value"><?= profile_escape(profile_age($me['DateOfBirth'] ?? null)) ?></div></div>
                <div class="profile-field"><div class="profile-field-label">Gender</div><div class="profile-field-value"><?= profile_escape(profile_gender_label($me['Gender'] ?? null)) ?></div></div>
            </div>
            <div id="contactForm" class="profile-hidden">
                <form method="post" class="profile-form" data-validate>
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="contact">
                    <div class="profile-view-grid">
                        <div class="form-group">
                            <label class="form-label" for="Phone">Phone Number</label>
                            <input class="form-control" id="Phone" name="Phone" type="tel" inputmode="numeric" maxlength="10" pattern="05[0-9]{8}" placeholder="05XXXXXXXX" required value="<?= profile_escape($me['Phone']) ?>">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="Email">Email Address</label>
                            <input class="form-control" id="Email" name="Email" type="email" required maxlength="100" value="<?= profile_escape($me['Email']) ?>">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="DateOfBirth">Date of Birth</label>
                            <input class="form-control" id="DateOfBirth" name="DateOfBirth" type="date" min="<?= date('Y-m-d', strtotime('-100 years')) ?>" max="<?= date('Y-m-d', strtotime('-15 years')) ?>" required value="<?= profile_escape($me['DateOfBirth']) ?>">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="Gender">Gender</label>
                            <select class="form-control" id="Gender" name="Gender" required data-search data-nosearch>
                                <option value="">Select gender</option>
                                <option value="M" <?= $me['Gender'] === 'M' ? 'selected' : '' ?>>Male</option>
                                <option value="F" <?= $me['Gender'] === 'F' ? 'selected' : '' ?>>Female</option>
                            </select>
                        </div>
                    </div>
                    <div class="profile-form-actions">
                        <button class="btn btn-primary btn-sm" type="submit">Save Changes</button>
                        <button class="btn btn-ghost btn-sm" type="button" onclick="toggleProfileForm('contactForm')">Cancel</button>
                    </div>
                </form>
            </div>
        </section>

        <section class="profile-section">
            <div class="profile-section-header">
                <h2>Password</h2>
                <button type="button" class="icon-btn" onclick="toggleProfileForm('passwordForm')"><?= icon('edit', 14) ?> Change Password</button>
            </div>
            <div class="profile-view-grid">
                <div class="profile-field"><div class="profile-field-label">Password</div><div class="profile-field-value">••••••••</div></div>
            </div>
            <div id="passwordForm" class="profile-hidden">
                <form method="post" class="profile-form" data-validate>
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="change_password">
                    <div class="profile-view-grid">
                        <div class="form-group">
                            <label class="form-label" for="current_password">Current Password</label>
                            <input class="form-control" id="current_password" name="current_password" type="password" required autocomplete="current-password">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="new_password">New Password</label>
                            <input class="form-control" id="new_password" name="new_password" type="password" required minlength="8" autocomplete="new-password">
                            <small class="profile-empty">At least 8 characters, including an uppercase and a lowercase letter.</small>
                        </div>
                    </div>
                    <div class="profile-form-actions">
                        <button class="btn btn-primary btn-sm" type="submit">Save Changes</button>
                        <button class="btn btn-ghost btn-sm" type="button" onclick="toggleProfileForm('passwordForm')">Cancel</button>
                    </div>
                </form>
            </div>
        </section>

        <section class="profile-section">
            <div class="profile-section-header">
                <h2>Education</h2>
                <div class="profile-header-actions">
                    <button type="button" class="icon-btn" onclick="toggleProfileForm('educationForm')"><?= icon('edit', 14) ?> Edit Status</button>
                    <button type="button" class="icon-btn" onclick="toggleProfileForm('studyForm')">+ Add Study</button>
                </div>
            </div>

            <div class="profile-view-grid" id="educationView">
                <div class="profile-field"><div class="profile-field-label">Educational Status</div><div class="profile-field-value"><?= profile_escape($me['EducationalStatus'] ?: '—') ?></div></div>
            </div>

            <div id="educationForm" class="profile-hidden">
                <form method="post" class="profile-form" data-validate>
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="education">
                    <div class="form-group">
                        <label class="form-label" for="EducationalStatus">Educational Status</label>
                        <select class="form-control" id="EducationalStatus" name="EducationalStatus" required data-search data-nosearch>
                            <?php foreach (EDU_STATUSES as $status): ?>
                                <option value="<?= profile_escape($status) ?>" <?= $me['EducationalStatus'] === $status ? 'selected' : '' ?>><?= profile_escape($status) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="profile-form-actions">
                        <button class="btn btn-primary btn-sm" type="submit">Save Changes</button>
                        <button class="btn btn-ghost btn-sm" type="button" onclick="toggleProfileForm('educationForm')">Cancel</button>
                    </div>
                </form>
            </div>

            <div class="profile-subheading">Studies</div>
            <?php if (!$studies): ?>
                <p class="profile-empty">No studies have been added yet.</p>
            <?php else: foreach ($studies as $study): ?>
                <div class="profile-record">
                    <h3 class="profile-record-title"><?= profile_escape($study['DegreeLevel']) ?> — <?= profile_escape($study['FieldOfStudy']) ?></h3>
                    <div class="profile-record-subtitle">
                        <?= profile_escape($study['UniversityName']) ?> · <?= (int)$study['GraduationYear'] ?>
                    </div>
                    <?php if (count($studies) > 1): ?>
                        <div class="profile-record-actions">
                            <button
                                type="button"
                                class="profile-danger-btn"
                                onclick="openConfirmModal('removeStudyModal', <?= (int)$study['FieldID'] ?>)"
                            ><?= icon('delete', 14) ?> Remove</button>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; endif; ?>

            <?php if (count($studies) <= 1): ?>
                <p class="study-min-note">You can't delete this study — at least one study is required on your profile.</p>
            <?php endif; ?>


            <div id="studyForm" class="profile-inline-form profile-hidden">
                <form method="post" class="profile-form" data-validate>
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="add_study">
                    <div class="profile-view-grid">
                        <div class="form-group">
                            <label class="form-label" for="StudyDegree">Degree Level</label>
                            <select class="form-control" id="StudyDegree" name="DegreeLevel" required data-search>
                                <option value="">Select degree level</option>
                                <?php foreach (PROFILE_DEGREES as $degree): ?>
                                    <option value="<?= profile_escape($degree) ?>"><?= profile_escape($degree) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group" data-lookup-group>
                            <label class="form-label" for="StudyField">Field of Study</label>
                            <div class="lookup-pick">
                                <select class="form-control" id="StudyField" name="FieldOfStudy" required data-search>
                                    <option value="">Select field of study</option>
                                    <?php foreach (FIELDS as $f): if ($f === 'Other') continue; ?>
                                        <option value="<?= profile_escape($f) ?>"><?= profile_escape($f) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <input type="hidden" class="lookup-flag" name="FieldOfStudy" value="Other" disabled>
                            <button type="button" class="lookup-hint" data-lookup-hint>Can&rsquo;t find your field of study? <b>Click here to add it</b></button>
                            <input class="form-control lookup-other-input lookup-hidden" id="StudyFieldOther" name="FieldOther" maxlength="100" placeholder="Tell us your field of study" autocomplete="off">
                            <div class="field-error" style="display:none;"></div>
                            <button type="button" class="lookup-hint lookup-back lookup-hidden" data-lookup-back>Back to the list</button>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="UniversityName">University / Institution</label>
                            <input class="form-control" id="UniversityName" name="UniversityName" required maxlength="100">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="GraduationYear">Graduation Year</label>
                            <input class="form-control" id="GraduationYear" name="GraduationYear" type="number" min="1900" max="2100" required>
                        </div>
                    </div>
                    <div class="profile-form-actions">
                        <button class="btn btn-primary btn-sm" type="submit">Add Study</button>
                        <button class="btn btn-ghost btn-sm" type="button" onclick="toggleProfileForm('studyForm')">Cancel</button>
                    </div>
                </form>
            </div>
        </section>

        <section class="profile-section">
            <div class="profile-section-header">
                <h2>Experience</h2>
                <button type="button" class="icon-btn" onclick="toggleProfileForm('experienceForm')">+ Add Experience</button>
            </div>
            <?php if (!$experiences): ?>
                <p class="profile-empty">No experience has been added yet.</p>
            <?php else: foreach ($experiences as $experience): ?>
                <div class="profile-record">
                    <div class="profile-record-header">
                        <h3 class="profile-record-title"><?= profile_escape($experience['JobTitle']) ?></h3>
                        <button type="button" class="icon-btn" onclick="editRecord('experience', <?= (int)$experience['UserExperienceID'] ?>)"><?= icon('edit', 14) ?> Edit</button>
                    </div>
                    <div class="profile-record-subtitle">
                        <?= profile_escape($experience['ExperienceName']) ?> · <?= profile_escape($experience['Organization']) ?><br>
                        <?= profile_escape(profile_date($experience['StartDate'] ?? null)) ?> – <?= !empty($experience['EndDate']) ? profile_escape(profile_date($experience['EndDate'])) : 'Present' ?>
                        <?php $durationText = profile_duration($experience['StartDate'] ?? null, $experience['EndDate'] ?? null); ?>
                        <?php if ($durationText !== ''): ?> · <?= profile_escape($durationText) ?><?php endif; ?>
                    </div>
                    <div class="profile-record-actions">
                        <button
                            type="button"
                            class="profile-danger-btn"
                            onclick="openConfirmModal('removeExperienceModal', <?= (int)$experience['UserExperienceID'] ?>)"
                        ><?= icon('delete', 14) ?> Remove</button>
                    </div>
                </div>
            <?php endforeach; endif; ?>

            <div id="experienceForm" class="profile-inline-form profile-hidden">
                <?php if (!$experienceOptions): ?>
                    <p class="profile-empty">You have already added every available experience type.</p>
                    <div class="profile-form-actions">
                        <button class="btn btn-ghost btn-sm" type="button" onclick="toggleProfileForm('experienceForm')">Close</button>
                    </div>
                <?php else: ?>
                <form method="post" class="profile-form" data-validate>
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="add_experience">
                    
                    <div class="form-group" data-lookup-group>
                        <label class="form-label" for="ExperienceID">Experience Type</label>
                        <div class="lookup-pick">
                        <select class="form-control" id="ExperienceID" name="ExperienceID" required data-search>
                            <option value="">Select experience type</option>
                            <?php foreach ($experienceOptions as $opt): ?>
                                <option value="<?= (int)$opt['ExperienceID'] ?>"><?= profile_escape($opt['ExperienceName']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        </div>
                        <input type="hidden" class="lookup-flag" name="ExperienceID" value="__other__" disabled>
                        <button type="button" class="lookup-hint" data-lookup-hint>Can&rsquo;t find your experience type? <b>Click here to add it</b></button>
                        <input type="text" name="ExperienceOther" id="ExperienceOther" class="form-control lookup-other-input lookup-hidden" maxlength="100" placeholder="Type your experience type" autocomplete="off">
                        <div class="field-error" style="display:none;"></div>
                        <button type="button" class="lookup-hint lookup-back lookup-hidden" data-lookup-back>Back to the list</button>
                    </div>
                    <div class="form-group"><label class="form-label" for="JobTitle">Job Title</label><input class="form-control" id="JobTitle" name="JobTitle" required maxlength="50"></div>
                    <div class="form-group"><label class="form-label" for="Organization">Organization</label><input class="form-control" id="Organization" name="Organization" required maxlength="100"></div>
                    <div class="profile-view-grid">
                        <div class="form-group"><label class="form-label" for="StartDate">Start Date</label><input class="form-control" id="StartDate" name="StartDate" type="date" required></div>
                        <div class="form-group"><label class="form-label" for="EndDate">End Date</label><input class="form-control" id="EndDate" name="EndDate" type="date"><small class="profile-empty">Leave blank if this experience is ongoing.</small></div>
                    </div>
                    <div class="profile-form-actions">
                        <button class="btn btn-primary btn-sm" type="submit">Add Experience</button>
                        <button class="btn btn-ghost btn-sm" type="button" onclick="toggleProfileForm('experienceForm')">Cancel</button>
                    </div>
                </form>
                <?php endif; ?>
            </div>

            <div id="editExperienceForm" class="profile-inline-form profile-hidden">
                <form method="post" class="profile-form" data-validate>
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="edit_experience">
                    <input type="hidden" name="UserExperienceID" id="UserExperienceID" value="">
                    
                    <div class="form-group" data-lookup-group>
                        <label class="form-label" for="EditExperienceID">Experience Type</label>
                        <div class="lookup-pick">
                        <select class="form-control" id="EditExperienceID" name="ExperienceID" required data-search>
                            <?php foreach ($allExperienceTypes as $opt): ?>
                                <option value="<?= (int)$opt['ExperienceID'] ?>"><?= profile_escape($opt['ExperienceName']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        </div>
                        <input type="hidden" class="lookup-flag" name="ExperienceID" value="__other__" disabled>
                        <button type="button" class="lookup-hint" data-lookup-hint>Can&rsquo;t find your experience type? <b>Click here to add it</b></button>
                        <input type="text" name="ExperienceOther" id="EditExperienceOther" class="form-control lookup-other-input lookup-hidden" maxlength="100" placeholder="Type your experience type" autocomplete="off">
                        <div class="field-error" style="display:none;"></div>
                        <button type="button" class="lookup-hint lookup-back lookup-hidden" data-lookup-back>Back to the list</button>
                    </div>
                    <div class="form-group"><label class="form-label" for="EditJobTitle">Job Title</label><input class="form-control" id="EditJobTitle" name="JobTitle" required maxlength="50"></div>
                    <div class="form-group"><label class="form-label" for="EditOrganization">Organization</label><input class="form-control" id="EditOrganization" name="Organization" required maxlength="100"></div>
                    <div class="profile-view-grid">
                        <div class="form-group"><label class="form-label" for="EditStartDate">Start Date</label><input class="form-control" id="EditStartDate" name="StartDate" type="date" required></div>
                        <div class="form-group"><label class="form-label" for="EditEndDate">End Date</label><input class="form-control" id="EditEndDate" name="EndDate" type="date"><small class="profile-empty">Leave blank if this experience is ongoing.</small></div>
                    </div>
                    <div class="profile-form-actions">
                        <button class="btn btn-primary btn-sm" type="submit">Save Changes</button>
                        <button class="btn btn-ghost btn-sm" type="button" onclick="toggleProfileForm('editExperienceForm')">Cancel</button>
                    </div>
                </form>
            </div>
        </section>

        <section class="profile-section">
            <div class="profile-section-header">
                <h2>Qualifications</h2>
                <button type="button" class="icon-btn" onclick="toggleProfileForm('qualificationForm')">+ Add Qualification</button>
            </div>
            <?php if (!$qualifications): ?>
                <p class="profile-empty">No qualifications have been added yet.</p>
            <?php else: foreach ($qualifications as $qualification): ?>
                <div class="profile-record">
                    <div class="profile-record-header">
                        <h3 class="profile-record-title"><?= profile_escape($qualification['QualificationName']) ?></h3>
                        <button type="button" class="icon-btn" onclick="editRecord('qualification', <?= (int)$qualification['UserQualificationID'] ?>)"><?= icon('edit', 14) ?> Edit</button>
                    </div>
                    <div class="profile-record-subtitle">
                        <?= profile_escape($qualification['Institution']) ?>
                        <?php if (!empty($qualification['YearObtained'])): ?> · <?= (int)$qualification['YearObtained'] ?><?php endif; ?>
                        <?php if (!empty($qualification['Duration'])): ?> · <?= (int)$qualification['Duration'] ?> month(s)<?php endif; ?>
                    </div>
                   <div class="profile-record-actions">
                        <button
                            type="button"
                            class="profile-danger-btn"
                            onclick="openConfirmModal('removeQualificationModal', <?= (int)$qualification['UserQualificationID'] ?>)"
                        ><?= icon('delete', 14) ?> Remove</button>
                    </div>
                </div>
            <?php endforeach; endif; ?>

            <div id="qualificationForm" class="profile-inline-form profile-hidden">
                <?php if (!$qualificationOptions): ?>
                    <p class="profile-empty">You have already added every available qualification.</p>
                    <div class="profile-form-actions">
                        <button class="btn btn-ghost btn-sm" type="button" onclick="toggleProfileForm('qualificationForm')">Close</button>
                    </div>
                <?php else: ?>
                <form method="post" class="profile-form" data-validate>
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="add_qualification">
                    <div class="form-group" data-lookup-group>
                        <label class="form-label" for="QualificationID">Qualification</label>
                        <div class="lookup-pick">
                        <select class="form-control" id="QualificationID" name="QualificationID" required data-search>
                            <option value="">Select qualification</option>
                            <?php foreach ($qualificationOptions as $opt): ?>
                                <option value="<?= (int)$opt['QualificationID'] ?>"><?= profile_escape($opt['QualificationName']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        </div>
                        <input type="hidden" class="lookup-flag" name="QualificationID" value="__other__" disabled>
                        <button type="button" class="lookup-hint" data-lookup-hint>Can&rsquo;t find your qualification? <b>Click here to add it</b></button>
                        <input type="text" name="QualificationOther" id="QualificationOther" class="form-control lookup-other-input lookup-hidden" maxlength="100" placeholder="Type your qualification" autocomplete="off">
                        <div class="field-error" style="display:none;"></div>
                        <button type="button" class="lookup-hint lookup-back lookup-hidden" data-lookup-back>Back to the list</button>
                    </div>
                    <div class="form-group"><label class="form-label" for="Institution">Institution</label><input class="form-control" id="Institution" name="Institution" required maxlength="100"></div>
                    <div class="profile-view-grid">
                        <div class="form-group"><label class="form-label" for="YearObtained">Year Obtained</label><input class="form-control" id="YearObtained" name="YearObtained" type="number" min="1900" max="<?= date('Y') ?>" required></div>
                        <div class="form-group"><label class="form-label" for="Duration">Duration (months)</label><input class="form-control" id="Duration" name="Duration" type="number" min="1" max="120"><small class="profile-empty">Optional (1–120 months).</small></div>
                    </div>
                    <div class="profile-form-actions">
                        <button class="btn btn-primary btn-sm" type="submit">Add Qualification</button>
                        <button class="btn btn-ghost btn-sm" type="button" onclick="toggleProfileForm('qualificationForm')">Cancel</button>
                    </div>
                </form>
                <?php endif; ?>
            </div>

                <div id="editQualificationForm" class="profile-inline-form profile-hidden">
                <form method="post" class="profile-form" data-validate>
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="edit_qualification">
                    <input type="hidden" name="UserQualificationID" id="UserQualificationID" value="">
                    <div class="form-group" data-lookup-group>
                        <label class="form-label" for="EditQualificationID">Qualification</label>
                        <div class="lookup-pick">
                        <select class="form-control" id="EditQualificationID" name="QualificationID" required data-search>
                            <?php foreach ($allQualificationTypes as $opt): ?>
                                <option value="<?= (int)$opt['QualificationID'] ?>"><?= profile_escape($opt['QualificationName']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        </div>
                        <input type="hidden" class="lookup-flag" name="QualificationID" value="__other__" disabled>
                        <button type="button" class="lookup-hint" data-lookup-hint>Can&rsquo;t find your qualification? <b>Click here to add it</b></button>
                        <input type="text" name="QualificationOther" id="EditQualificationOther" class="form-control lookup-other-input lookup-hidden" maxlength="100" placeholder="Type your qualification" autocomplete="off">
                        <div class="field-error" style="display:none;"></div>
                        <button type="button" class="lookup-hint lookup-back lookup-hidden" data-lookup-back>Back to the list</button>
                    </div>
                    <div class="form-group"><label class="form-label" for="EditInstitution">Institution</label><input class="form-control" id="EditInstitution" name="Institution" required maxlength="100"></div>
                    <div class="profile-view-grid">
                        <div class="form-group"><label class="form-label" for="EditYearObtained">Year Obtained</label><input class="form-control" id="EditYearObtained" name="YearObtained" type="number" min="1900" max="<?= date('Y') ?>" required></div>
                        <div class="form-group"><label class="form-label" for="EditDuration">Duration (months)</label><input class="form-control" id="EditDuration" name="Duration" type="number" min="1" max="120"><small class="profile-empty">Optional.</small></div>
                    </div>
                    <div class="profile-form-actions">
                        <button class="btn btn-primary btn-sm" type="submit">Save Changes</button>
                        <button class="btn btn-ghost btn-sm" type="button" onclick="toggleProfileForm('editQualificationForm')">Cancel</button>
                    </div>
                </form>
            </div>
        </section>

        <section class="profile-section">
            <div class="profile-section-header">
                <h2>Skills</h2>
                <button type="button" class="icon-btn" onclick="toggleProfileForm('skillsForm')"><?= icon('edit', 14) ?> Edit Skills</button>
            </div>
            <div class="profile-chip-list" id="skillsView">
                <?php
                $visibleSkills = array_values(array_filter($skills, fn($skill) => in_array((int)$skill['SkillID'], $selectedSkills, true)));
                ?>
                <?php if (!$visibleSkills): ?>
                    <span class="profile-empty">No skills have been selected yet.</span>
                <?php else: foreach ($visibleSkills as $skill): ?>
                    <span class="profile-chip"><?= profile_escape($skill['SkillName']) ?></span>
                <?php endforeach; endif; ?>
            </div>
            <div id="skillsForm" class="profile-hidden">
                <form method="post" class="profile-form" data-validate>
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="skills">
                    <?php if (!$skills): ?>
                        <p class="profile-empty">No skills are available in the database yet.</p>
                    <?php else: ?>
                        <div class="form-group" id="skillGroup">
                            <label class="form-label" for="SkillsSelect">Skills</label>
                            <select class="form-control" id="SkillsSelect" name="Skills[]" multiple data-search data-placeholder="Select skills">
                                <?php foreach ($skills as $skill): ?>
                                    <option value="<?= (int)$skill['SkillID'] ?>" <?= in_array((int)$skill['SkillID'], $selectedSkills, true) ? 'selected' : '' ?>><?= profile_escape($skill['SkillName']) ?></option>
                                <?php endforeach; ?>
                                </select>
                                <button type="button" class="lookup-hint" id="profileAddSkill">Can&rsquo;t find your skill? <b>Click here to add it</b></button>
                                <div class="lookup-box lookup-hidden" id="profileOtherSkillEntry">
                                    <input type="text" id="profileOtherSkill" class="form-control"
                                        maxlength="50" placeholder="Type your skill" autocomplete="off">
                                    <button type="button" class="btn btn-primary btn-sm" id="confirmProfileSkill">Add</button>
                                </div>
                                <div class="lookup-error lookup-hidden" id="profileSkillError"></div>
                                <button type="button" class="lookup-hint lookup-back lookup-hidden" id="profileBackSkill">Back to the list</button>
                                <div id="profileCustomSkills" class="lookup-chip-row"></div>
                            
                        </div>
                    <?php endif; ?>
                    <div class="profile-form-actions">
                        <button class="btn btn-primary btn-sm" type="submit">Save Skills</button>
                        <button class="btn btn-ghost btn-sm" type="button" onclick="toggleProfileForm('skillsForm')">Cancel</button>
                    </div>
                </form>
            </div>
        </section>
    </div>
</div>
<?php
confirm_modal([
    'id'            => 'removeStudyModal',
    'title'         => 'Remove Study?',
    'message'       => 'Are you sure you want to remove this study from your profile?',
    'confirm_label' => 'Yes, Remove',
    'icon'          => 'trash',
    'variant'       => 'danger',
    'fields'        => [
        'action' => 'delete_study',
        'csrf'   => csrf_token(),
    ],
    'id_field'      => 'FieldID',
    ]);
    confirm_modal([
    'id'            => 'removeExperienceModal',
    'title'         => 'Remove Experience?',
    'message'       => 'Are you sure you want to remove this experience from your profile?',
    'confirm_label' => 'Yes, Remove',
    'icon'          => 'trash',
    'variant'       => 'danger',
    'fields'        => [
        'action' => 'delete_experience',
        'csrf'   => csrf_token(),
    ],
    'id_field'      => 'UserExperienceID',
]);

confirm_modal([
    'id'            => 'removeQualificationModal',
    'title'         => 'Remove Qualification?',
    'message'       => 'Are you sure you want to remove this qualification from your profile?',
    'confirm_label' => 'Yes, Remove',
    'icon'          => 'trash',
    'variant'       => 'danger',
    'fields'        => [
        'action' => 'delete_qualification',
        'csrf'   => csrf_token(),
    ],
    'id_field'      => 'UserQualificationID',
]);
?>
<style>.pw-wrap {
    position: relative;
    display: flex;
    align-items: center;
}

.pw-wrap .form-control {
    width: 100%;
    padding-right: 40px;
}

.pw-eye {
    position: absolute;
    right: 10px;
    background: transparent;
    border: none;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 4px;
    color: inherit;
}

.pw-eye svg {
    width: 18px;
    height: 18px;
}

.pw-eye .eye-off {
    display: none;
}

.pw-eye.shown .eye-on {
    display: none;
}

.pw-eye.shown .eye-off {
    display: inline;
}
</style>
<script>
    const DASH_PHONE_USER_RE = /^05\d{8}$/;
    const DASH_NAME_RE = /^[\p{L}\s'-]+$/u;

/* Toast: slides down, stays for a few seconds, then slides up and is removed. */
(function () {
    const toast = document.getElementById('successToast');
    if (!toast) return;
    document.body.appendChild(toast);
    function hide() {
        toast.classList.remove('is-shown');
        setTimeout(function () { toast.remove(); }, 400);
    }
    requestAnimationFrame(function () { toast.classList.add('is-shown'); });
    const timer = setTimeout(hide, 3500);
    toast.querySelector('.ufuq-toast-close').addEventListener('click', function () {
        clearTimeout(timer);
        hide();
    });
})();

/* Drop-down list with search: turns <select data-search> into a list you can type in.
   One choice (experience, qualification, city, ...) or several (skills, with chips).
   The real <select> stays in the form, so saving works the same. */
function makeSearchSelect(select) {
    const multiple = select.multiple;
    const wrap = document.createElement('div');
    wrap.className = 'search-select';
    select.parentNode.insertBefore(wrap, select);
    wrap.appendChild(select);

    const firstEmpty = Array.from(select.options).find(function (o) { return o.value === ''; });
    const placeholder = select.dataset.placeholder || (firstEmpty ? firstEmpty.textContent : 'Select...');

    const toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.className = 'form-control search-select-toggle';
    toggle.setAttribute('aria-haspopup', 'listbox');
    toggle.setAttribute('aria-expanded', 'false');
    if (select.id) toggle.id = select.id + 'Toggle';
    toggle.innerHTML = '<span class="search-select-text"></span><span class="search-select-caret" aria-hidden="true">&#9662;</span>';
    wrap.appendChild(toggle);
    select._searchToggle = toggle;
    if (select.id) {
        const label = document.querySelector('label[for="' + select.id + '"]');
        if (label) label.htmlFor = toggle.id;
    }

    const panel = document.createElement('div');
    panel.className = 'search-select-panel';
    panel.hidden = true;
    panel.innerHTML = '<input type="text" class="form-control search-select-search" placeholder="Search..." autocomplete="off"><div class="search-select-list" role="listbox"></div><div class="search-select-empty" hidden>No matches found</div>';
    wrap.appendChild(panel);
    const search = panel.querySelector('.search-select-search');
    if (select.hasAttribute('data-nosearch')) {   // short lists: same box, no search field
        search.hidden = true;
        panel.querySelector('.search-select-list').style.marginTop = '0';
    }
    const list = panel.querySelector('.search-select-list');
    const empty = panel.querySelector('.search-select-empty');

    let chips = null;
    if (multiple) {
        chips = document.createElement('div');
        chips.className = 'search-select-chips';
        wrap.insertBefore(chips, toggle);   // the chips are shown above the drop-down
    }

    Array.from(select.options).forEach(function (opt) {
        if (opt.value === '') return;
        const row = document.createElement(multiple ? 'label' : 'div');
        row.className = 'search-select-option';
        row.dataset.value = opt.value;
        row.dataset.text = opt.textContent.toLowerCase();
        if (multiple) {
            const box = document.createElement('input');
            box.type = 'checkbox';
            box.checked = opt.selected;
            box.addEventListener('change', function () {
                opt.selected = box.checked;
                select.dispatchEvent(new Event('change'));
            });
            row.appendChild(box);
        } else {
            row.setAttribute('role', 'option');
            row.addEventListener('click', function () {
                select.value = opt.value;
                select.dispatchEvent(new Event('change'));
                close();
                toggle.focus();
            });
        }
        const text = document.createElement('span');
        text.textContent = opt.textContent;
        row.appendChild(text);
        list.appendChild(row);
    });

    function refresh() {
        const chosen = Array.from(select.selectedOptions).filter(function (o) { return o.value !== ''; });
        const textEl = toggle.querySelector('.search-select-text');
        if (multiple) {
            textEl.textContent = chosen.length ? chosen.length + ' selected' : placeholder;
            list.querySelectorAll('.search-select-option').forEach(function (row) {
                const opt = Array.from(select.options).find(function (o) { return o.value === row.dataset.value; });
                row.querySelector('input').checked = !!(opt && opt.selected);
            });
            chips.innerHTML = '';
            chosen.forEach(function (opt) {
                const chip = document.createElement('span');
                chip.className = 'lookup-chip';
                chip.textContent = opt.textContent;
                const remove = document.createElement('button');
                remove.type = 'button';
                remove.setAttribute('aria-label', 'Remove ' + opt.textContent);
                remove.innerHTML = '&times;';
                remove.addEventListener('click', function () {
                    opt.selected = false;
                    select.dispatchEvent(new Event('change'));
                });
                chip.appendChild(remove);
                chips.appendChild(chip);
            });
        } else {
            textEl.textContent = chosen.length ? chosen[0].textContent : placeholder;
            list.querySelectorAll('.search-select-option').forEach(function (row) {
                row.classList.toggle('is-selected', row.dataset.value === select.value);
            });
        }
        textEl.classList.toggle('is-placeholder', chosen.length === 0);
    }

    function open() {
        document.querySelectorAll('.search-select.is-open').forEach(function (other) {
            if (other !== wrap) other._close();
        });
        panel.hidden = false;
        wrap.classList.add('is-open');
        toggle.setAttribute('aria-expanded', 'true');
        search.value = '';
        filter();
        search.focus();
    }

    function close() {
        panel.hidden = true;
        wrap.classList.remove('is-open');
        toggle.setAttribute('aria-expanded', 'false');
    }
    wrap._close = close;

    function filter() {
        const q = search.value.trim().toLowerCase();
        let shown = 0;
        list.querySelectorAll('.search-select-option').forEach(function (row) {
            const match = row.dataset.text.indexOf(q) !== -1;
            row.hidden = !match;
            if (match) shown++;
        });
        empty.hidden = shown !== 0;
    }

    toggle.addEventListener('click', function () { panel.hidden ? open() : close(); });
    search.addEventListener('input', filter);
    search.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            if (!multiple) {
                const first = list.querySelector('.search-select-option:not([hidden])');
                if (first) first.click();
            }
        }
        if (e.key === 'Escape') { close(); toggle.focus(); }
    });
    document.addEventListener('click', function (e) { if (!wrap.contains(e.target)) close(); });
    select.addEventListener('change', refresh);
    refresh();
}

document.querySelectorAll('select[data-search]').forEach(makeSearchSelect);
/* "Can't find it? Click here to add it" for field of study, experience and qualification.
   In this mode the drop-down is replaced by a text box. The name is sent the same way as before:
   the hidden .lookup-flag takes the place of the drop-down ('__other__' or 'Other') and the text box is sent with it. */
const LOOKUP_NAME_RE = /^\.?[\p{L}\p{N}][\p{L}\p{N}\s.&()+#'\/-]*$/u;
function lookupParts(group) {
    return {
        select: group.querySelector('select'),
        pick: group.querySelector('.lookup-pick'),
        flag: group.querySelector('.lookup-flag'),
        hint: group.querySelector('[data-lookup-hint]'),
        box: group.querySelector('.lookup-other-input'),
        back: group.querySelector('[data-lookup-back]')
    };
}
/* other = true: the user types a new name. other = false: the user chooses from the list. */
function lookupSetOther(group, other) {
    const p = lookupParts(group);
    if (p.select.dataset.req === undefined) p.select.dataset.req = p.select.required ? '1' : '';
    p.select.disabled = other;
    p.select.required = !other && p.select.dataset.req === '1';
    p.flag.disabled = !other;
    p.box.required = other;
    p.pick.classList.toggle('lookup-hidden', other);
    p.hint.classList.toggle('lookup-hidden', other);
    p.box.classList.toggle('lookup-hidden', !other);
    p.back.classList.toggle('lookup-hidden', !other);
    if (!other) {
        p.box.value = '';
        setFieldError(p.box, '');
        setFieldError(p.select, '');
        p.select.value = p.select.dataset.orig || '';
        p.select.dispatchEvent(new Event('change', { bubbles: true }));
    }
}
function lookupResetAll() {
    document.querySelectorAll('[data-lookup-group]').forEach(function (group) {
        if (!lookupParts(group).flag.disabled) lookupSetOther(group, false);
    });
    const sg = document.getElementById('skillGroup');
    if (sg && sg._setMode) {
        sg.querySelectorAll('#profileCustomSkills .lookup-chip').forEach(function (chip) { chip.remove(); });
        sg._setMode(false);
    }
}
(function () {
    const DASH_EYE =
        '<svg class="eye-on" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"/><circle cx="12" cy="12" r="3"/></svg>' +
        '<svg class="eye-off" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.94 17.94A10.9 10.9 0 0 1 12 19c-7 0-11-7-11-7a19.8 19.8 0 0 1 5.06-5.94M9.9 4.24A10.9 10.9 0 0 1 12 5c7 0 11 7 11 7a19.7 19.7 0 0 1-3.17 4.19M14.12 14.12a3 3 0 1 1-4.24-4.24"/><path d="M1 1l22 22"/></svg>';

    function addDashEye(input) {
        if (!input || input.dataset.eye) return;
        input.dataset.eye = '1';

        const wrap = document.createElement('div');
        wrap.className = 'pw-wrap';
        input.parentNode.insertBefore(wrap, input);
        wrap.appendChild(input);

        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'pw-eye';
        btn.setAttribute('aria-label', 'Show password');
        btn.innerHTML = DASH_EYE;

        btn.addEventListener('click', function () {
            const show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            btn.classList.toggle('shown', show);
            btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        });

        wrap.appendChild(btn);
    }

    document.querySelectorAll('#passwordForm input[type="password"]').forEach(addDashEye);
})();
document.querySelectorAll('[data-lookup-group]').forEach(function (group) {
    const p = lookupParts(group);
    if (!p.select || !p.flag || !p.hint || !p.box || !p.back) return;
    p.hint.addEventListener('click', function () { lookupSetOther(group, true); p.box.focus(); });
    p.back.addEventListener('click', function () { lookupSetOther(group, false); });
    p.box.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') e.preventDefault();
        if (e.key === 'Escape') { e.preventDefault(); lookupSetOther(group, false); }
    });
    /* When the form is sent: a name that is already in the list is chosen from the list. */
    const form = group.closest('form');
    if (form) form.addEventListener('submit', function () {
        if (p.flag.disabled) return;
        const name = p.box.value.trim().replace(/\s+/g, ' ').toLowerCase();
        const listed = Array.from(p.select.options).find(function (o) { return o.value && o.textContent.trim().toLowerCase() === name; });
        if (listed) {
            lookupSetOther(group, false);
            p.select.value = listed.value;
            p.select.dispatchEvent(new Event('change', { bubbles: true }));
        }
    }, true);
});
/* Field validation (same as the other forms): the field turns red and the message shows under it.
   Errors found by the server (for example "Email already registered") are shown the same way. */
const PW_RULE = /^(?=.*[a-z])(?=.*[A-Z]).{8,}$/;
const PW_TEXT = <?= json_encode(PW_MSG) ?>;
const FIELD_RULES = {
    Phone: { msg: 'Please enter a valid phone number.' },
    DateOfBirth: { msg: 'Date of birth must correspond to an age between 15 and 100.' },
    new_password: { strong: true, notSameAs: 'current_password' },
    GraduationYear: { msg: 'Please enter a valid graduation year.' },
    YearObtained: { msg: 'Please enter a valid year obtained.' },
    Duration: { msg: 'Duration must be between 1 and 120 months.' },
    EndDate: { after: 'StartDate', afterMsg: 'End date cannot be earlier than start date.' },
    EditYearObtained: { msg: 'Please enter a valid year obtained.' },
    EditDuration: { msg: 'Duration must be between 1 and 120 months.' },
    EditEndDate: { after: 'EditStartDate', afterMsg: 'End date cannot be earlier than start date.' }
};

function setFieldError(el, msg) {
    el.classList.toggle('invalid', !!msg);
    if (el._searchToggle) el._searchToggle.classList.toggle('invalid', !!msg);
    const holder = el.closest('.form-group') || el.closest('form');
    let box = holder.querySelector(':scope > .field-error');
    if (!box) {
        box = document.createElement('div');
        box.className = 'field-error';
        holder.appendChild(box);
    }
    box.textContent = msg || '';
    box.style.display = msg ? 'block' : 'none';
}

function checkField(el) {
    const rule = FIELD_RULES[el.id] || {};
    if (el.type === 'file') {
        const file = el.files[0];
        if (!file) return el.required ? 'Please choose an image.' : '';
        return /\.(png|jpe?g)$/i.test(file.name) ? '' : 'Please upload a PNG, JPG or JPEG image.';
    }
    if (el.type === 'checkbox') return '';
    const v = (el.value || '').trim();
    if (el.required && v === '') return 'This field is required.';
    if (v === '') return '';
    if (el.type === 'email' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v)) return 'Please enter a valid email address.';
    if (el.type === 'url') {
        try { if (!/^https?:$/.test(new URL(v).protocol)) return 'Please enter a valid website URL.'; }
        catch (_e) { return 'Please enter a valid website URL.'; }
    }
    if (el.classList.contains('lookup-other-input') && !LOOKUP_NAME_RE.test(v.replace(/\s+/g, ' '))) return 'Please use letters, numbers and common punctuation only.';
    if (el.getAttribute('pattern') && !new RegExp('^(?:' + el.getAttribute('pattern') + ')$').test(v)) return rule.msg || 'Please enter a valid value.';
    if (el.type === 'number') {
        const n = Number(v);
        if (!Number.isInteger(n) || (el.min !== '' && n < Number(el.min)) || (el.max !== '' && n > Number(el.max))) return rule.msg || 'Please enter a valid number.';
    }
    if (el.type === 'date' && ((el.min && v < el.min) || (el.max && v > el.max))) return rule.msg || 'Please enter a valid date.';
    if (rule.strong && !PW_RULE.test(el.value)) return PW_TEXT;
    if (rule.notSameAs) {
        const other = document.getElementById(rule.notSameAs);
        if (other && other.value !== '' && other.value === el.value) return 'New password must be different from the current password.';
    }
    if (el.minLength > 0 && v.length < el.minLength) return rule.minMsg || ('Please enter at least ' + el.minLength + ' characters.');
    if (rule.after) {
        const start = document.getElementById(rule.after);
        if (start && start.value && v < start.value) return rule.afterMsg;
    }
    if (el.id === 'Phone' && !DASH_PHONE_USER_RE.test(v)) {
        return 'Phone number must start with 05 and be 10 digits (e.g. 05XXXXXXXX).';
    }
    if ((el.id === 'FirstName' || el.id === 'LastName') && !DASH_NAME_RE.test(v)) {
        return 'Please use letters only.';
    }
    return '';
}

document.querySelectorAll('form[data-validate]').forEach(function (form) {
    form.noValidate = true;
    const fields = Array.from(form.querySelectorAll('input, select, textarea'))
        .filter(function (el) { return el.name && el.type !== 'hidden'; });

    fields.forEach(function (el) {
        /* Red star next to the label of each required field. */
        if (el.required && el.id) {
            const label = form.querySelector('label[for="' + el.id + '"], label[for="' + el.id + 'Toggle"]');
            if (label && !label.querySelector('.required-mark')) label.insertAdjacentHTML('beforeend', '<span class="required-mark">*</span>');
        }
        ['input', 'change'].forEach(function (evt) {
            el.addEventListener(evt, function () {
                if (el.classList.contains('invalid')) setFieldError(el, checkField(el));
            });
        });
    });

    form.addEventListener('submit', function (e) {
        let first = null;
        fields.forEach(function (el) {
            const msg = checkField(el);
            setFieldError(el, msg);
            if (msg && !first) first = el;
        });
        if (first) {
            e.preventDefault();
            if (first.type !== 'file') (first._searchToggle || first).focus();
        }
    });
});

document.addEventListener('DOMContentLoaded', function () {
    const serverError = <?= json_encode($fieldError, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    if (!serverError) return;
    const panel = document.getElementById(serverError.form);
    if (panel && panel.classList.contains('profile-hidden')) {
        if (serverError.field === 'pictureInput' || serverError.field === 'logoInput') panel.classList.remove('profile-hidden');
        else toggleProfileForm(serverError.form);
    }
    /* Keep what the user typed (passwords are never sent back). */
    Object.keys(serverError.old || {}).forEach(function (name) {
        const el = panel ? panel.querySelector('[name="' + name + '"]') : null;
        if (el && ['file', 'password', 'checkbox'].indexOf(el.type) === -1) {
            el.value = serverError.old[name];
            if (el.tagName === 'SELECT') el.dispatchEvent(new Event('change'));
        }
    });

if (serverError.form === 'editExperienceForm') fillEditRecord('experience', +((serverError.old || {}).UserExperienceID || 0));
if (serverError.form === 'editQualificationForm') fillEditRecord('qualification', +((serverError.old || {}).UserQualificationID || 0));
    /* The name the user typed (not in the list) is shown again in its text box. */
    if (panel) panel.querySelectorAll('[data-lookup-group]').forEach(function (group) {
        const p = lookupParts(group);
        const old = serverError.old || {};
        if (p.flag && old[p.flag.name] === p.flag.value) {
            lookupSetOther(group, true);
            p.box.value = old[p.box.name] || '';
        }
    });
    const field = document.getElementById(serverError.field);
    if (field) {
        setFieldError(field, serverError.message);
        if (field.type !== 'file') (field._searchToggle || field).focus();
    }
});

/* New picture: show a preview, then save it only when "Save Changes" is clicked. */
function previewImage(input, panelId) {
    const panel = document.getElementById(panelId);
    const avatar = document.querySelector('.profile-avatar');
    if (!input.files.length || !panel || !avatar) return;
    panel.querySelector('[data-file-name]').textContent = input.files[0].name;
    panel.classList.remove('profile-hidden');
    const formatError = checkField(input);
    setFieldError(input, formatError);
    if (formatError) {
        if (avatar.dataset.original !== undefined) avatar.innerHTML = avatar.dataset.original;
        return;
    }
    if (avatar.dataset.original === undefined) avatar.dataset.original = avatar.innerHTML;
    const img = document.createElement('img');
    img.src = URL.createObjectURL(input.files[0]);
    img.alt = 'New picture preview';
    avatar.innerHTML = '';
    avatar.appendChild(img);
    panel.querySelector('[data-file-name]').textContent = input.files[0].name;
    panel.classList.remove('profile-hidden');
    panel.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}

function cancelImage(inputId, panelId) {
    const input = document.getElementById(inputId);
    const panel = document.getElementById(panelId);
    const avatar = document.querySelector('.profile-avatar');
    if (input) {
        input.value = '';
        setFieldError(input, '');
    }
    if (avatar && avatar.dataset.original !== undefined) avatar.innerHTML = avatar.dataset.original;
    if (panel) panel.classList.add('profile-hidden');
}

/* Edit an experience / qualification: fill the edit form with the saved values and open it. */
const EDIT_DATA = {
    experience: <?= json_encode(array_column($experiences, null, 'UserExperienceID'), JSON_HEX_TAG | JSON_HEX_AMP) ?>,
    qualification: <?= json_encode(array_column($qualifications, null, 'UserQualificationID'), JSON_HEX_TAG | JSON_HEX_AMP) ?>
};

function fillEditRecord(kind, id) {
    const row = (EDIT_DATA[kind] || {})[id];
    if (!row) return;
    lookupResetAll();
    if (kind === 'experience') {
        document.getElementById('UserExperienceID').value = id;
        const editExp = document.getElementById('EditExperienceID');
        editExp.value = row.ExperienceID;
        editExp.dataset.orig = editExp.value;
        editExp.dispatchEvent(new Event('change', { bubbles: true }));
        document.getElementById('EditJobTitle').value = row.JobTitle || '';
        document.getElementById('EditOrganization').value = row.Organization || '';
        document.getElementById('EditStartDate').value = row.StartDate || '';
        document.getElementById('EditEndDate').value = row.EndDate || '';
    } else {
        document.getElementById('UserQualificationID').value = id;
        const editQual = document.getElementById('EditQualificationID');
        editQual.value = row.QualificationID;
        editQual.dataset.orig = editQual.value;
        editQual.dispatchEvent(new Event('change', { bubbles: true }));
        document.getElementById('EditInstitution').value = row.Institution || '';
        document.getElementById('EditYearObtained').value = row.YearObtained || '';
        document.getElementById('EditDuration').value = row.Duration || '';
    }
}

function editRecord(kind, id) {
    const panelId = kind === 'experience' ? 'editExperienceForm' : 'editQualificationForm';
    const panel = document.getElementById(panelId);
    if (!panel) return;
    fillEditRecord(kind, id);
    panel.querySelectorAll('.invalid').forEach(function (el) { setFieldError(el, ''); });
    if (panel.classList.contains('profile-hidden')) toggleProfileForm(panelId);
    else panel.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}




function toggleProfileForm(id) {
    const target = document.getElementById(id);
    if (!target) return;
    const willOpen = target.classList.contains('profile-hidden');

    document.querySelectorAll('.profile-inline-form, #nameForm, #contactForm, #passwordForm, #educationForm, #skillsForm')
        .forEach(form => form.classList.add('profile-hidden'));
    lookupResetAll();

    if (willOpen) {
        target.classList.remove('profile-hidden');
        target.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }
}

/* Add custom Skills. */
(function () {
    const showButton = document.getElementById('showOtherSkill');
    const entry = document.getElementById('otherSkillEntry');
    const input = document.getElementById('skillOtherInput');
    const addButton = document.getElementById('addOtherSkill');
    const select = document.getElementById('skillSelect');

    if (showButton) {
        showButton.addEventListener('click', function () {
            showButton.classList.add('hidden');
            showButton.style.setProperty('display', 'none', 'important');
            if (entry) {
                entry.hidden = false;
                entry.classList.remove('hidden');
                entry.style.display = 'block';
            }
            if (input) {
                input.hidden = false;
                input.focus();
            }
        });
    }

    if (!entry || !input || !addButton) return;

    addButton.addEventListener('click', function () {
        const name = input.value.trim().replace(/\s+/g, ' ');

        if (!name || name.length > 50) {
            input.focus();
            return;
        }

        const exists = select
            ? Array.from(select.options).some(function (option) {
                  return option.textContent.trim().toLowerCase() === name.toLowerCase();
              })
            : false;

        const alreadyAdded = Array.from(
            document.querySelectorAll('input[name="skills_other[]"]')
        ).some(function (item) {
            return item.value.toLowerCase() === name.toLowerCase();
        });

        if (exists || alreadyAdded) {
            alert('This skill has already been added.');
            input.focus();
            return;
        }

        const hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.name = 'skills_other[]';
        hidden.value = name;

        const chip = document.createElement('span');
        chip.className = 'chip';

        const label = document.createElement('span');
        label.textContent = name;

        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'chip-x';
        remove.textContent = '×';
        remove.setAttribute('aria-label', 'Remove ' + name);

        remove.addEventListener('click', function () {
            chip.remove();
        });

        chip.append(hidden, label, remove);

        let container = document.getElementById('customSkillsList');

        if (!container) {
            container = document.createElement('div');
            container.id = 'customSkillsList';
            container.className = 'chip-list';
            entry.parentElement.after(container);
        }

        container.appendChild(chip);

        input.value = '';
        entry.hidden = true;
        entry.classList.add('hidden');
        entry.style.display = 'none';

        if (showButton) {
            showButton.classList.remove('hidden');
            showButton.style.removeProperty('display');
        }
    });

    input.addEventListener('keydown', function (event) {
        if (event.key === 'Enter') {
            event.preventDefault();
            addButton.click();
        }
    });
})();
/* Skills: "Can't find your skill? Click here to add it". New skills are sent as SkillsOther[]. */
(function () {
    const group = document.getElementById('skillGroup');
    const select = document.getElementById('SkillsSelect');
    const hint = document.getElementById('profileAddSkill');
    const box = document.getElementById('profileOtherSkillEntry');
    const input = document.getElementById('profileOtherSkill');
    const add = document.getElementById('confirmProfileSkill');
    const errorBox = document.getElementById('profileSkillError');
    const back = document.getElementById('profileBackSkill');
    const chips = document.getElementById('profileCustomSkills');
    if (!group || !select || !hint || !box || !input || !add || !errorBox || !back || !chips) return;

    /* The new skills (chips) are shown above the drop-down, right after the chosen skills. */
    const skillWrap = select.closest('.search-select');
    const skillToggle = skillWrap && skillWrap.querySelector('.search-select-toggle');
    if (skillToggle) skillWrap.insertBefore(chips, skillToggle);

    function showError(msg) { errorBox.textContent = msg; errorBox.classList.remove('lookup-hidden'); }
    function setMode(other) {
        group.classList.toggle('lookup-adding', other);
        hint.classList.toggle('lookup-hidden', other);
        box.classList.toggle('lookup-hidden', !other);
        back.classList.toggle('lookup-hidden', !other);
        if (!other) { input.value = ''; errorBox.classList.add('lookup-hidden'); }
    }
    group._setMode = setMode;

    hint.addEventListener('click', function () { setMode(true); input.focus(); });
    back.addEventListener('click', function () { setMode(false); });
    input.addEventListener('input', function () { errorBox.classList.add('lookup-hidden'); });

    add.addEventListener('click', function () {
        const name = input.value.trim().replace(/\s+/g, ' ');
        if (!name) { showError('Type the skill first.'); input.focus(); return; }
        if (name.length > Number(input.maxLength)) { showError('Maximum ' + input.maxLength + ' characters allowed.'); input.focus(); return; }

        /* already in the list: choose it from the list for the user */
        const listed = Array.from(select.options).find(function (o) { return o.value && o.textContent.trim().toLowerCase() === name.toLowerCase(); });
        if (listed) {
            if (!listed.selected) { listed.selected = true; select.dispatchEvent(new Event('change')); }
            setMode(false);
            return;
        }
        if (!LOOKUP_NAME_RE.test(name)) { showError('Please use letters, numbers and common punctuation only.'); input.focus(); return; }

        /* already typed before: nothing more to add */
        const again = Array.from(chips.querySelectorAll('input[name="SkillsOther[]"]')).some(function (i) { return i.value.toLowerCase() === name.toLowerCase(); });
        if (again) { setMode(false); return; }

        const chip = document.createElement('span');
        chip.className = 'lookup-chip';
        const hidden = document.createElement('input');
        hidden.type = 'hidden'; hidden.name = 'SkillsOther[]'; hidden.value = name;
        const label = document.createElement('span');
        label.textContent = name;
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.setAttribute('aria-label', 'Remove ' + name);
        remove.innerHTML = '&times;';
        remove.addEventListener('click', function () { chip.remove(); });
        chip.append(hidden, label, remove);
        chips.appendChild(chip);
        setMode(false);
    });

    input.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') { e.preventDefault(); add.click(); }
        if (e.key === 'Escape') { e.preventDefault(); setMode(false); }
    });
})();


const dashPhoneInput = document.getElementById('Phone');
if (dashPhoneInput) {
    dashPhoneInput.addEventListener('input', function () {
        this.value = this.value.replace(/\D/g, '').slice(0, 10);
    });
}

['FirstName', 'LastName'].forEach(function (id) {
    const el = document.getElementById(id);
    if (!el) return;
    el.addEventListener('input', function () {
        if (this.value.length > 30) this.value = this.value.slice(0, 30);
    });
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
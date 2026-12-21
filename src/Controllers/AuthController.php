<?php
// =======================================================
// Authentication Controller
// =======================================================

class AuthController {
    public static function login(PDO $pdo): void {
        $data = json_decode(file_get_contents('php://input'), true) ?? [];
        $email = trim(strtolower($data['email'] ?? ''));
        $password = $data['password'] ?? '';

        if (empty($email) || empty($password)) {
            Response::error("Please provide both email address and password.", 422);
        }

        StudentController::ensureProjectImagesTable($pdo);

        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($password, $user['password_hash'])) {
            Response::unauthorized("Invalid email or password credentials.");
        }

        if (!(bool)$user['is_active']) {
            Response::forbidden("Your account has been deactivated. Please contact the administrator.");
        }

        $token = Auth::createToken([
            'sub'   => (string)$user['id'],
            'role'  => $user['role'],
            'email' => $user['email']
        ]);

        Response::json([
            'access_token' => $token,
            'token_type'   => 'bearer',
            'user'         => Auth::formatUserResponse($user, $pdo)
        ]);
    }

    public static function registerStudent(PDO $pdo): void {
        $data = json_decode(file_get_contents('php://input'), true) ?? [];

        $name = trim($data['name'] ?? '');
        $rawEmail = $data['email'] ?? '';
        $rawStudentId = $data['student_id'] ?? '';
        $rawSection = $data['section'] ?? '';
        $rawCgpa = $data['cgpa'] ?? null;
        $password = $data['password'] ?? '';

        if (empty($name) || empty($rawEmail) || empty($rawStudentId) || empty($rawSection) || $rawCgpa === null || $rawCgpa === '' || empty($password)) {
            Response::error("All fields (Full Name, Roll Number, CGPA, Section, Email, Password) are required.", 422);
        }

        if (!is_numeric($rawCgpa) || (float)$rawCgpa < 0 || (float)$rawCgpa > 4.0) {
            Response::error("Please provide a valid CGPA between 0.00 and 4.00.", 422);
        }
        $cgpa = round((float)$rawCgpa, 2);

        // 1. Email format (@tuf.edu.pk)
        $email = Auth::validateStudentEmail($rawEmail);

        // 2. Roll number format
        $studentId = Auth::validateRollNumber($rawStudentId);

        // 3. Section validation (5A, 5B, 5C)
        $section = Auth::validateSection($rawSection);

        // 4. Password length
        if (strlen($password) < 8) {
            Response::error("Password must be at least 8 characters in length.", 422);
        }

        // 5. Duplicate checks
        $checkUser = $pdo->prepare("SELECT id FROM users WHERE email = ?");
        $checkUser->execute([$email]);
        if ($checkUser->fetchColumn()) {
            Response::error("An account is already registered with this university email address.", 409);
        }

        $checkSid = $pdo->prepare("SELECT id FROM student_profiles WHERE student_id = ?");
        $checkSid->execute([$studentId]);
        if ($checkSid->fetchColumn()) {
            Response::error("A student profile with this Student ID is already registered in the system.", 409);
        }

        // Ensure cgpa column exists cleanly (non-destructive)
        require_once __DIR__ . '/StudentController.php';
        StudentController::ensureProjectImagesTable($pdo);

        // 6. Computer Science Department & 5th Semester defaults
        $deptId = isset($data['department_id']) && !empty($data['department_id']) ? (int)$data['department_id'] : null;
        if (!$deptId) {
            $csDept = $pdo->query("SELECT id FROM departments WHERE code = 'DCS' LIMIT 1")->fetchColumn();
            if (!$csDept) {
                $csDept = $pdo->query("SELECT id FROM departments LIMIT 1")->fetchColumn();
            }
            $deptId = $csDept ? (int)$csDept : 1;
        }

        $degreeProgram = trim($data['degree_program'] ?? '') ?: 'BS Computer Science';
        $semester = isset($data['semester']) ? (int)$data['semester'] : 5;

        // 7. Insert User & Profile inside transaction
        $pdo->beginTransaction();
        try {
            $insUser = $pdo->prepare("
                INSERT INTO users (name, email, password_hash, role, is_active, email_verified_at)
                VALUES (?, ?, ?, 'student', 1, CURRENT_TIMESTAMP)
            ");
            $insUser->execute([
                $name,
                $email,
                password_hash($password, PASSWORD_BCRYPT)
            ]);
            $userId = (int)$pdo->lastInsertId();

            $insProfile = $pdo->prepare("
                INSERT INTO student_profiles (user_id, student_id, department_id, degree_program, semester, section, cgpa)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            $insProfile->execute([
                $userId,
                $studentId,
                $deptId,
                $degreeProgram,
                $semester,
                $section,
                $cgpa
            ]);

            // Welcome Notification
            $notif = $pdo->prepare("
                INSERT INTO notifications (user_id, title, message, notification_type)
                VALUES (?, 'Welcome to the Project Portal', 'Your student account has been registered successfully. You may now submit your project.', 'welcome')
            ");
            $notif->execute([$userId]);

            $pdo->commit();

            $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
            $stmt->execute([$userId]);
            $newUser = $stmt->fetch();

            $token = Auth::createToken([
                'sub'   => (string)$userId,
                'role'  => 'student',
                'email' => $email
            ]);

            Response::json([
                'access_token' => $token,
                'token_type'   => 'bearer',
                'user'         => Auth::formatUserResponse($newUser, $pdo)
            ]);
        } catch (Exception $e) {
            $pdo->rollBack();
            Response::error("Registration error: " . $e->getMessage(), 500);
        }
    }

    public static function me(PDO $pdo): void {
        $user = Auth::requireAuth($pdo);
        Response::json($user);
    }

    public static function logout(): void {
        Response::json(['message' => 'Logged out successfully.']);
    }
}

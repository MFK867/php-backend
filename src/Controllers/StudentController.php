<?php
// =======================================================
// Student Project Controller
// =======================================================

class StudentController {
    private static bool $imagesTableChecked = false;
    private static bool $settingsTableChecked = false;

    public const DEFAULT_DEADLINE_ISO = '2026-12-21T12:00:00+05:00';
    public const DEFAULT_SECTION_DEADLINES = [
        '5A' => '2026-12-21T12:00:00+05:00',
        '5B' => '2026-12-23T12:00:00+05:00',
        '5C' => '2026-12-22T11:00:00+05:00',
    ];

    public static function ensureSettingsTable(PDO $pdo): void {
        if (self::$settingsTableChecked) {
            return;
        }
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS portal_settings (
                    setting_key TEXT PRIMARY KEY,
                    setting_value TEXT NOT NULL,
                    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                )
            ");
            $ins = $pdo->prepare("INSERT OR IGNORE INTO portal_settings (setting_key, setting_value) VALUES (?, ?)");
        } else {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `portal_settings` (
                    `setting_key` VARCHAR(100) PRIMARY KEY,
                    `setting_value` TEXT NOT NULL,
                    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
            $ins = $pdo->prepare("INSERT IGNORE INTO portal_settings (setting_key, setting_value) VALUES (?, ?)");
        }

        $ins->execute(['submission_deadline_iso', self::DEFAULT_DEADLINE_ISO]);
        $ins->execute(['submission_deadline_enabled', '1']);
        foreach (self::DEFAULT_SECTION_DEADLINES as $sec => $iso) {
            $ins->execute(["submission_deadline_{$sec}", $iso]);
        }

        self::$settingsTableChecked = true;
    }

    private static function upsertSetting(PDO $pdo, string $key, string $val): void {
        self::ensureSettingsTable($pdo);
        $chk = $pdo->prepare("SELECT COUNT(*) FROM portal_settings WHERE setting_key = ?");
        $chk->execute([$key]);
        if ((int)$chk->fetchColumn() > 0) {
            $pdo->prepare("UPDATE portal_settings SET setting_value = ?, updated_at = CURRENT_TIMESTAMP WHERE setting_key = ?")
                ->execute([$val, $key]);
        } else {
            $pdo->prepare("INSERT INTO portal_settings (setting_key, setting_value) VALUES (?, ?)")
                ->execute([$key, $val]);
        }
    }

    public static function getDeadlineInfoForSection(PDO $pdo, string $section = '5A'): array {
        self::ensureSettingsTable($pdo);
        $normSec = Auth::normalizeSection($section);
        if (!isset(self::DEFAULT_SECTION_DEADLINES[$normSec])) {
            $normSec = '5A';
        }

        $stmt = $pdo->query("SELECT setting_key, setting_value FROM portal_settings WHERE setting_key IN ('submission_deadline_iso', 'submission_deadline_enabled', 'submission_deadline_5A', 'submission_deadline_5B', 'submission_deadline_5C')");
        $map = [];
        foreach ($stmt->fetchAll() as $row) {
            $map[$row['setting_key']] = $row['setting_value'];
        }

        $secKey = "submission_deadline_{$normSec}";
        $deadlineIso = $map[$secKey] ?? self::DEFAULT_SECTION_DEADLINES[$normSec];
        $enabled = ($map['submission_deadline_enabled'] ?? '1') === '1';
        $deadlineUnix = strtotime($deadlineIso);
        if ($deadlineUnix === false) {
            $deadlineIso = self::DEFAULT_SECTION_DEADLINES[$normSec];
            $deadlineUnix = strtotime($deadlineIso);
        }

        $now = time();
        $secondsRemaining = max(0, $deadlineUnix - $now);
        $isClosed = $enabled && ($now >= $deadlineUnix);

        return [
            'section'           => $normSec,
            'deadline_iso'      => $deadlineIso,
            'deadline_unix'     => $deadlineUnix,
            'is_enabled'        => $enabled,
            'is_closed'         => $isClosed,
            'seconds_remaining' => $secondsRemaining,
            'server_now_iso'    => gmdate('c', $now),
            'server_now_unix'   => $now,
        ];
    }

    public static function getDeadlineInfo(PDO $pdo): array {
        return self::getDeadlineInfoForSection($pdo, '5A');
    }

    public static function studentHasChangesRequested(PDO $pdo, int $studentUserId): bool {
        $stmt = $pdo->prepare("
            SELECT pr.review_status, pr.title_status
            FROM projects p
            JOIN project_reviews pr ON pr.project_id = p.id
            WHERE p.student_owner_id = ?
            LIMIT 1
        ");
        $stmt->execute([$studentUserId]);
        $row = $stmt->fetch();
        if (!$row) {
            return false;
        }
        $rev = strtolower(trim((string)($row['review_status'] ?? '')));
        $title = strtolower(trim((string)($row['title_status'] ?? '')));
        return in_array($rev, ['changes required', 'revision required'], true)
            || $title === 'revision required';
    }

    public static function assertBeforeDeadline(PDO $pdo, ?array $user = null): void {
        if ($user !== null && in_array($user['role'] ?? '', ['teacher', 'admin'], true)) {
            return;
        }

        $section = '5A';
        if ($user !== null && !empty($user['student_profile']['section'])) {
            $section = (string)$user['student_profile']['section'];
        }

        $info = self::getDeadlineInfoForSection($pdo, $section);
        if ($info['is_closed']) {
            if ($user !== null && isset($user['id']) && self::studentHasChangesRequested($pdo, (int)$user['id'])) {
                return;
            }
            Response::error("Submission deadline for Section {$info['section']} has passed. Uploads and project modifications are closed.", 403);
        }
    }

    public static function getSubmissionDeadline(PDO $pdo): void {
        $user = Auth::getCurrentUser($pdo);

        // Students strictly receive ONLY their own section's deadline
        if ($user && ($user['role'] ?? '') === 'student') {
            $sec = $user['student_profile']['section'] ?? '5A';
            Response::json(self::getDeadlineInfoForSection($pdo, $sec));
        }

        // Teachers / Admins receive all three section deadlines
        if ($user && in_array($user['role'] ?? '', ['teacher', 'admin'], true)) {
            $sections = [
                '5A' => self::getDeadlineInfoForSection($pdo, '5A'),
                '5B' => self::getDeadlineInfoForSection($pdo, '5B'),
                '5C' => self::getDeadlineInfoForSection($pdo, '5C'),
            ];
            $focusSec = Auth::normalizeSection($_GET['section'] ?? '5C');
            if (!isset($sections[$focusSec])) {
                $focusSec = '5C';
            }
            $payload = $sections[$focusSec];
            $payload['sections'] = $sections;
            Response::json($payload);
        }

        $reqSec = $_GET['section'] ?? '5C';
        Response::json(self::getDeadlineInfoForSection($pdo, $reqSec));
    }

    public static function updateSubmissionDeadline(PDO $pdo): void {
        Auth::requireAuth($pdo, ['teacher', 'admin']);
        $data = json_decode(file_get_contents('php://input'), true) ?? [];

        $section = Auth::normalizeSection((string)($data['section'] ?? '5C'));
        if (!isset(self::DEFAULT_SECTION_DEADLINES[$section])) {
            $section = '5C';
        }

        if (isset($data['deadline_iso'])) {
            $raw = trim((string)$data['deadline_iso']);
            $ts = strtotime($raw);
            if ($ts === false) {
                Response::error("Invalid deadline date/time format.", 422);
            }
            $dt = new DateTime('@' . $ts);
            $dt->setTimezone(new DateTimeZone('+05:00'));
            self::upsertSetting($pdo, "submission_deadline_{$section}", $dt->format(DateTime::ATOM));
        }

        if (isset($data['is_enabled'])) {
            $enabledFlag = ((bool)$data['is_enabled']) ? '1' : '0';
            self::upsertSetting($pdo, 'submission_deadline_enabled', $enabledFlag);
        }

        $sections = [
            '5A' => self::getDeadlineInfoForSection($pdo, '5A'),
            '5B' => self::getDeadlineInfoForSection($pdo, '5B'),
            '5C' => self::getDeadlineInfoForSection($pdo, '5C'),
        ];
        $payload = $sections[$section];
        $payload['sections'] = $sections;
        Response::json($payload);
    }

    public static function ensureProjectImagesTable(PDO $pdo): void {
        if (self::$imagesTableChecked) {
            return;
        }
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS project_images (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    project_id INTEGER NOT NULL,
                    image_slot TEXT NOT NULL,
                    image_label TEXT NOT NULL,
                    image_url TEXT NOT NULL,
                    display_order INTEGER NOT NULL DEFAULT 1,
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE,
                    UNIQUE (project_id, image_slot)
                )
            ");
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS project_fundings (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    project_id INTEGER NOT NULL,
                    organization_name TEXT NOT NULL,
                    application_url TEXT NOT NULL,
                    screenshot_url TEXT NOT NULL,
                    display_order INTEGER NOT NULL DEFAULT 1,
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE
                )
            ");
        } else {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `project_images` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `project_id` INT NOT NULL,
                    `image_slot` VARCHAR(50) NOT NULL,
                    `image_label` VARCHAR(100) NOT NULL,
                    `image_url` VARCHAR(500) NOT NULL,
                    `display_order` INT NOT NULL DEFAULT 1,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    CONSTRAINT `fk_pi_prj` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE,
                    UNIQUE KEY `uk_prj_slot` (`project_id`, `image_slot`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `project_fundings` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `project_id` INT NOT NULL,
                    `organization_name` VARCHAR(255) NOT NULL,
                    `application_url` VARCHAR(500) NOT NULL,
                    `screenshot_url` VARCHAR(500) NOT NULL,
                    `display_order` INT NOT NULL DEFAULT 1,
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    CONSTRAINT `fk_pfund_prj` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        }

        // Non-destructive column & rubric migrations (preserve all existing data)
        try {
            $pdo->query("SELECT cgpa FROM student_profiles LIMIT 1");
        } catch (Exception $e) {
            if ($driver === 'sqlite') {
                $pdo->exec("ALTER TABLE student_profiles ADD COLUMN cgpa REAL NULL");
            } else {
                $pdo->exec("ALTER TABLE student_profiles ADD COLUMN `cgpa` DECIMAL(3,2) NULL AFTER `section`");
            }
        }

        try {
            $pdo->query("SELECT working_image_url FROM projects LIMIT 1");
        } catch (Exception $e) {
            if ($driver === 'sqlite') {
                $pdo->exec("ALTER TABLE projects ADD COLUMN working_image_url TEXT NULL");
            } else {
                $pdo->exec("ALTER TABLE projects ADD COLUMN `working_image_url` VARCHAR(500) NULL AFTER `title_image_url`");
            }
        }

        try {
            $pdo->query("SELECT is_active FROM evaluation_criteria LIMIT 1");
        } catch (Exception $e) {
            if ($driver === 'sqlite') {
                $pdo->exec("ALTER TABLE evaluation_criteria ADD COLUMN is_active INTEGER NOT NULL DEFAULT 1");
            } else {
                $pdo->exec("ALTER TABLE evaluation_criteria ADD COLUMN `is_active` TINYINT(1) NOT NULL DEFAULT 1");
            }
        }

        // Ensure active 50-mark rubric exists without removing existing scores
        self::syncFiftyMarkRubric($pdo);

        // Keep evaluator display name synced to Hassan Abbas
        try {
            $pdo->exec("UPDATE users SET name = 'Hassan Abbas' WHERE LOWER(email) IN ('hrabbas7777@gmail.com', 'hrabbas7744@gmail.com') OR name = 'H. R. Abbas'");
        } catch (\Throwable $e) {
            // Non-blocking
        }

        self::$imagesTableChecked = true;
    }

    public static function syncFiftyMarkRubric(PDO $pdo): void {
        $rubric50 = [
            ['name' => 'Carousel (5 Images)', 'maximum_marks' => 5.0, 'description' => 'Visual clarity and completeness of the 5 project carousel slides.', 'display_order' => 1],
            ['name' => 'AI / Explanatory Video', 'maximum_marks' => 5.0, 'description' => '2-3 minute explanatory video covering problem, architecture, and demo.', 'display_order' => 2],
            ['name' => 'Documentation', 'maximum_marks' => 5.0, 'description' => 'Project documentation completeness, formatting, and technical clarity.', 'display_order' => 3],
            ['name' => 'Funding', 'maximum_marks' => 10.0, 'description' => 'Funding applications with verified organization names, links, and screenshots.', 'display_order' => 4],
            ['name' => 'Project - UI', 'maximum_marks' => 5.0, 'description' => 'User interface polish, responsiveness, and usability.', 'display_order' => 5],
            ['name' => 'Project - Mapping', 'maximum_marks' => 10.0, 'description' => 'System mapping, data modeling, and requirement-to-feature alignment.', 'display_order' => 6],
            ['name' => 'Project - Completion', 'maximum_marks' => 10.0, 'description' => 'Overall functional completion, reliability, and end-to-end execution.', 'display_order' => 7],
        ];

        $activeNames = array_column($rubric50, 'name');
        $placeholders = implode(',', array_fill(0, count($activeNames), '?'));

        // Deactivate legacy criteria (e.g. old 100-mark rows) without breaking foreign keys
        $deactStmt = $pdo->prepare("UPDATE evaluation_criteria SET is_active = 0 WHERE name NOT IN ($placeholders)");
        $deactStmt->execute($activeNames);

        $checkStmt = $pdo->prepare("SELECT id FROM evaluation_criteria WHERE name = ?");
        $updStmt = $pdo->prepare("UPDATE evaluation_criteria SET maximum_marks = ?, description = ?, display_order = ?, is_active = 1 WHERE id = ?");
        $insStmt = $pdo->prepare("INSERT INTO evaluation_criteria (name, maximum_marks, description, display_order, is_active) VALUES (?, ?, ?, ?, 1)");

        foreach ($rubric50 as $item) {
            $checkStmt->execute([$item['name']]);
            $id = $checkStmt->fetchColumn();
            if ($id) {
                $updStmt->execute([$item['maximum_marks'], $item['description'], $item['display_order'], (int)$id]);
            } else {
                $insStmt->execute([$item['name'], $item['maximum_marks'], $item['description'], $item['display_order']]);
            }
        }
    }

    public static function formatProject(array $p, PDO $pdo, bool $includeMarks = true): array {
        $projectId = (int)$p['id'];
        self::ensureProjectImagesTable($pdo);

        // 1. Owner & Profile
        $stmtOwner = $pdo->prepare("
            SELECT u.name, u.email, sp.student_id, sp.degree_program, sp.semester, sp.section, sp.cgpa, d.name AS department_name
            FROM users u
            LEFT JOIN student_profiles sp ON sp.user_id = u.id
            LEFT JOIN departments d ON d.id = sp.department_id
            WHERE u.id = ?
        ");
        $stmtOwner->execute([(int)$p['student_owner_id']]);
        $owner = $stmtOwner->fetch() ?: [];

        // 2. Category
        $stmtCat = $pdo->prepare("SELECT id, name, description FROM project_categories WHERE id = ?");
        $stmtCat->execute([(int)$p['category_id']]);
        $category = $stmtCat->fetch() ?: null;

        // 3. Technologies
        $stmtTech = $pdo->prepare("
            SELECT t.id, t.name, t.category
            FROM project_technologies pt
            JOIN technologies t ON t.id = pt.technology_id
            WHERE pt.project_id = ?
            ORDER BY t.name ASC
        ");
        $stmtTech->execute([$projectId]);
        $technologies = $stmtTech->fetchAll();

        // 4. Team Members
        $stmtMembers = $pdo->prepare("
            SELECT id, student_name, student_id_number, student_email, member_role
            FROM project_members
            WHERE project_id = ?
            ORDER BY id ASC
        ");
        $stmtMembers->execute([$projectId]);
        $members = $stmtMembers->fetchAll();

        // 5. Files
        $stmtFiles = $pdo->prepare("
            SELECT id, file_type, original_filename, stored_filename, mime_type, file_size, uploaded_at
            FROM project_files
            WHERE project_id = ?
        ");
        $stmtFiles->execute([$projectId]);
        $files = $stmtFiles->fetchAll();

        $srsFile = null;
        $codeFile = null;
        $videoFile = null;
        foreach ($files as $f) {
            if ($f['file_type'] === 'srs') {
                $srsFile = $f;
            } elseif ($f['file_type'] === 'source_code') {
                $codeFile = $f;
            } elseif ($f['file_type'] === 'video') {
                $videoFile = $f;
            }
        }

        // 5b. Project Gallery Images
        $stmtImgs = $pdo->prepare("
            SELECT id, image_slot AS slot, image_label AS label, image_url AS url, display_order
            FROM project_images
            WHERE project_id = ?
            ORDER BY display_order ASC, id ASC
        ");
        $stmtImgs->execute([$projectId]);
        $projectImages = $stmtImgs->fetchAll();

        if (empty($projectImages) && !empty($p['title_image_url'])) {
            $projectImages = [[
                'id'            => null,
                'slot'          => 'title',
                'label'         => 'Title Image',
                'url'           => $p['title_image_url'],
                'display_order' => 1,
            ]];
        }

        $titleImageUrl = $p['title_image_url'];
        if (empty($titleImageUrl) && !empty($projectImages)) {
            foreach ($projectImages as $img) {
                if (($img['slot'] ?? '') === 'title' && !empty($img['url'])) {
                    $titleImageUrl = $img['url'];
                    break;
                }
            }
            if (empty($titleImageUrl)) {
                $titleImageUrl = $projectImages[0]['url'] ?? null;
            }
        }

        // 5c. Funding Applications
        $stmtFund = $pdo->prepare("
            SELECT id, organization_name, application_url, screenshot_url, display_order
            FROM project_fundings
            WHERE project_id = ?
            ORDER BY display_order ASC, id ASC
        ");
        $stmtFund->execute([$projectId]);
        $projectFundings = $stmtFund->fetchAll();

        // 6. Review & Supervisor Comments
        $stmtReview = $pdo->prepare("
            SELECT pr.title_status, pr.review_status, pr.teacher_comments, pr.reviewed_at,
                   u.name AS reviewer_name
            FROM project_reviews pr
            LEFT JOIN users u ON u.id = pr.teacher_id
            WHERE pr.project_id = ?
        ");
        $stmtReview->execute([$projectId]);
        $review = $stmtReview->fetch() ?: null;

        if ($review) {
            try {
                $stmtTitleHist = $pdo->prepare("
                    SELECT reason, reviewed_at
                    FROM title_review_history
                    WHERE project_id = ?
                    ORDER BY id DESC
                    LIMIT 1
                ");
                $stmtTitleHist->execute([$projectId]);
                $latestTitle = $stmtTitleHist->fetch();
                $review['title_comments'] = $latestTitle ? ($latestTitle['reason'] ?? null) : null;
            } catch (\Throwable $e) {
                $review['title_comments'] = null;
            }
        }

        // 7. Evaluation & Rubric Scores
        $stmtEval = $pdo->prepare("
            SELECT e.id, e.total_marks, e.percentage, e.overall_grade, e.overall_feedback,
                   e.evaluation_status, e.published_at, u.name AS evaluator_name
            FROM evaluations e
            LEFT JOIN users u ON u.id = e.teacher_id
            WHERE e.project_id = ?
        ");
        $stmtEval->execute([$projectId]);
        $evaluation = $stmtEval->fetch();

        if ($evaluation) {
            $stmtScores = $pdo->prepare("
                SELECT es.criteria_id, ec.name AS criteria_name, ec.maximum_marks, es.obtained_marks, es.comments
                FROM evaluation_scores es
                JOIN evaluation_criteria ec ON ec.id = es.criteria_id
                WHERE es.evaluation_id = ?
                ORDER BY ec.display_order ASC
            ");
            $stmtScores->execute([(int)$evaluation['id']]);
            $rawScores = $stmtScores->fetchAll();

            if ($includeMarks) {
                $evaluation['scores'] = $rawScores;
                $evaluation['total_marks'] = (float)$evaluation['total_marks'];
                $evaluation['percentage'] = (float)$evaluation['percentage'];
            } else {
                // Hide numerical marks/grade from students while showing evaluator name & remarks
                $evaluation = [
                    'id'                => (int)$evaluation['id'],
                    'evaluator_name'    => 'Hassan Abbas',
                    'overall_feedback'  => $evaluation['overall_feedback'],
                    'evaluation_status' => $evaluation['evaluation_status'],
                    'published_at'      => $evaluation['published_at'],
                    'scores'            => array_map(static function ($row) {
                        return [
                            'criteria_id'   => (int)$row['criteria_id'],
                            'criteria_name' => $row['criteria_name'],
                            'comments'      => $row['comments'],
                        ];
                    }, $rawScores),
                ];
            }
        }

        return [
            'id'                   => $projectId,
            'submission_code'      => $p['submission_code'],
            'student_owner_id'     => (int)$p['student_owner_id'],
            'project_title'        => $p['project_title'],
            'short_description'    => $p['short_description'],
            'detailed_description' => $p['detailed_description'],
            'problem_statement'    => $p['problem_statement'],
            'proposed_solution'    => $p['proposed_solution'],
            'objectives'           => $p['objectives'],
            'category_id'          => (int)$p['category_id'],
            'project_type'         => $p['project_type'],
            'academic_session'     => $p['academic_session'],
            'title_image_url'       => $titleImageUrl,
            'working_image_url'     => $p['working_image_url'] ?? null,
            'project_images'        => $projectImages,
            'project_fundings'      => $projectFundings,
            'is_locked'             => (bool)$p['is_locked'],
            'created_at'            => $p['created_at'],
            'updated_at'            => $p['updated_at'],
            'student_owner'         => [
                'name'  => $owner['name'] ?? 'Unknown',
                'email' => $owner['email'] ?? '',
            ],
            'student_profile'       => [
                'student_id'      => $owner['student_id'] ?? '',
                'degree_program'  => $owner['degree_program'] ?? 'BS Computer Science',
                'semester'        => (int)($owner['semester'] ?? 5),
                'section'         => Auth::normalizeSection($owner['section'] ?? '5A'),
                'cgpa'            => isset($owner['cgpa']) && $owner['cgpa'] !== null ? (float)$owner['cgpa'] : null,
                'department_name' => $owner['department_name'] ?? 'Department of Computer Science',
            ],
            'category'              => $category,
            'technologies'          => $technologies,
            'team_members'          => $members,
            'files'                 => $files,
            'project_document_file' => $srsFile,
            'srs_document_file'     => $srsFile,
            'code_archive_file'     => $codeFile,
            'video_file'            => $videoFile,
            'video_url'             => $videoFile ? ('/api/files/view-video/' . (int)$videoFile['id']) : null,
            'srs_file'              => $srsFile,
            'code_file'             => $codeFile,
            'review'               => $review,
            'evaluation'           => $evaluation,
        ];
    }

    public static function getMyProject(PDO $pdo): void {
        $user = Auth::requireAuth($pdo, ['student']);

        $stmt = $pdo->prepare("SELECT * FROM projects WHERE student_owner_id = ? LIMIT 1");
        $stmt->execute([(int)$user['id']]);
        $project = $stmt->fetch();

        if (!$project) {
            Response::json(null);
        }

        Response::json(self::formatProject($project, $pdo, false));
    }

    public static function getProjects(PDO $pdo): void {
        $user = Auth::requireAuth($pdo, ['student']);

        $stmt = $pdo->prepare("SELECT * FROM projects WHERE student_owner_id = ? ORDER BY id DESC");
        $stmt->execute([(int)$user['id']]);
        $projects = $stmt->fetchAll();

        $result = [];
        foreach ($projects as $p) {
            $result[] = self::formatProject($p, $pdo, false);
        }

        Response::json($result);
    }

    public static function getProjectDetail(PDO $pdo, int $id): void {
        $user = Auth::requireAuth($pdo);

        $stmt = $pdo->prepare("SELECT * FROM projects WHERE id = ?");
        $stmt->execute([$id]);
        $project = $stmt->fetch();

        if (!$project) {
            Response::notFound("Project not found.");
        }

        // Students can only view their own private project
        if ($user['role'] === 'student' && (int)$project['student_owner_id'] !== (int)$user['id']) {
            Response::forbidden("Unauthorized access: You may only view your own submitted project.");
        }

        $includeMarks = ($user['role'] !== 'student');
        Response::json(self::formatProject($project, $pdo, $includeMarks));
    }

    public static function createProject(PDO $pdo): void {
        $user = Auth::requireAuth($pdo, ['student']);
        self::assertBeforeDeadline($pdo, $user);
        $userId = (int)$user['id'];

        // 1. One project per student check
        $checkExisting = $pdo->prepare("SELECT id FROM projects WHERE student_owner_id = ?");
        $checkExisting->execute([$userId]);
        if ($checkExisting->fetchColumn()) {
            Response::error("You have already submitted a project. Each student is limited to only one project submission. Please edit your existing project.", 400);
        }

        $data = json_decode(file_get_contents('php://input'), true) ?? [];

        $title = trim($data['project_title'] ?? '');
        if ($title === '') {
            $title = 'Untitled Project';
        }
        $shortDesc = trim($data['short_description'] ?? '');
        $probStmt = trim($data['problem_statement'] ?? '');
        $objectives = trim($data['objectives'] ?? '');
        $catId = (int)($data['category_id'] ?? 0);
        if ($catId <= 0) {
            $catId = (int)($pdo->query("SELECT id FROM project_categories ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 1);
        }

        // 2. Team member validation: Max 2 additional members (1 lead + 2 = 3 students total)
        $members = $data['members'] ?? [];
        if (count($members) > 2) {
            Response::error("A project team can have at most 3 students (1 student lead + up to 2 team members).", 422);
        }

        // 3. Generate Submission Code: PRJ-YYYY-XXX
        $year = date('Y');
        $count = $pdo->query("SELECT COUNT(*) FROM projects")->fetchColumn();
        $code = sprintf("PRJ-%s-%03d", $year, $count + 1);

        // Ensure project_images table exists BEFORE starting transaction
        self::ensureProjectImagesTable($pdo);

        // Resolve title_image_url from project_images if provided
        $titleImgUrl = $data['title_image_url'] ?? null;
        if (empty($titleImgUrl) && !empty($data['project_images']) && is_array($data['project_images'])) {
            foreach ($data['project_images'] as $img) {
                if (!empty($img['url'])) {
                    $titleImgUrl = $img['url'];
                    break;
                }
            }
        }
        $workingImgUrl = $data['working_image_url'] ?? null;

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("
                INSERT INTO projects (
                    submission_code, student_owner_id, project_title, short_description,
                    detailed_description, problem_statement, proposed_solution, objectives,
                    category_id, project_type, academic_session, title_image_url, working_image_url
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $code,
                $userId,
                $title,
                $shortDesc,
                $data['detailed_description'] ?? $shortDesc,
                $probStmt,
                $data['proposed_solution'] ?? $shortDesc,
                $objectives,
                $catId,
                $data['project_type'] ?? 'Semester Project',
                $data['academic_session'] ?? 'Fall 2026',
                $titleImgUrl,
                $workingImgUrl
            ]);
            $projectId = (int)$pdo->lastInsertId();

            // Insert Leader in members table
            $insLeader = $pdo->prepare("
                INSERT INTO project_members (project_id, student_name, student_id_number, student_email, member_role)
                VALUES (?, ?, ?, ?, 'Leader')
            ");
            $insLeader->execute([
                $projectId,
                $user['name'],
                $user['student_profile']['student_id'] ?? 'Student',
                $user['email']
            ]);

            // Insert Additional Members
            $insMember = $pdo->prepare("
                INSERT INTO project_members (project_id, student_name, student_id_number, student_email, member_role)
                VALUES (?, ?, ?, ?, 'Member')
            ");
            foreach ($members as $m) {
                if (!empty($m['student_name'])) {
                    $insMember->execute([
                        $projectId,
                        trim($m['student_name']),
                        strtoupper(trim($m['student_id_number'] ?? '')),
                        trim($m['student_email'] ?? '')
                    ]);
                }
            }

            // Insert Technologies
            self::saveTechnologies($pdo, $projectId, $data);

            // Insert Gallery Images (5 slots)
            self::saveProjectImages($pdo, $projectId, $data);

            // Insert Funding Applications (5 entries)
            self::saveProjectFundings($pdo, $projectId, $data);

            // Create initial Project Review record
            $insReview = $pdo->prepare("
                INSERT INTO project_reviews (project_id, title_status, review_status)
                VALUES (?, 'Pending Approval', 'Submitted')
            ");
            $insReview->execute([$projectId]);

            $pdo->commit();

            $fetch = $pdo->prepare("SELECT * FROM projects WHERE id = ?");
            $fetch->execute([$projectId]);
            Response::json(self::formatProject($fetch->fetch(), $pdo, false));
        } catch (Exception $e) {
            $pdo->rollBack();
            Response::error("Project creation failed: " . $e->getMessage(), 500);
        }
    }

    public static function updateProject(PDO $pdo, int $id): void {
        $user = Auth::requireAuth($pdo, ['student']);
        self::assertBeforeDeadline($pdo, $user);
        $userId = (int)$user['id'];

        $stmt = $pdo->prepare("SELECT * FROM projects WHERE id = ? AND student_owner_id = ?");
        $stmt->execute([$id, $userId]);
        $project = $stmt->fetch();

        if (!$project) {
            Response::notFound("Project not found or not owned by you.");
        }

        if ((bool)$project['is_locked']) {
            Response::error("Cannot edit a locked or evaluated project.", 400);
        }

        $data = json_decode(file_get_contents('php://input'), true) ?? [];

        // Validate team member limit
        $members = $data['members'] ?? [];
        if (count($members) > 2) {
            Response::error("A project team can have at most 3 students (1 student lead + up to 2 team members).", 422);
        }

        // Ensure project_images table exists BEFORE starting transaction
        self::ensureProjectImagesTable($pdo);

        $titleImgUrl = $data['title_image_url'] ?? null;
        if (empty($titleImgUrl) && !empty($data['project_images']) && is_array($data['project_images'])) {
            foreach ($data['project_images'] as $img) {
                if (!empty($img['url'])) {
                    $titleImgUrl = $img['url'];
                    break;
                }
            }
        }
        $workingImgUrl = $data['working_image_url'] ?? null;

        $pdo->beginTransaction();
        try {
            $upd = $pdo->prepare("
                UPDATE projects SET
                    project_title = ?,
                    short_description = ?,
                    detailed_description = ?,
                    problem_statement = ?,
                    proposed_solution = ?,
                    objectives = ?,
                    category_id = ?,
                    academic_session = ?,
                    title_image_url = COALESCE(?, title_image_url),
                    working_image_url = COALESCE(?, working_image_url),
                    updated_at = CURRENT_TIMESTAMP
                WHERE id = ?
            ");
            $upd->execute([
                trim($data['project_title'] ?? $project['project_title']),
                trim($data['short_description'] ?? $project['short_description']),
                trim($data['detailed_description'] ?? $project['detailed_description']),
                trim($data['problem_statement'] ?? $project['problem_statement']),
                trim($data['proposed_solution'] ?? $project['proposed_solution']),
                trim($data['objectives'] ?? $project['objectives']),
                (int)($data['category_id'] ?? $project['category_id']),
                trim($data['academic_session'] ?? $project['academic_session']),
                $titleImgUrl,
                $workingImgUrl,
                $id
            ]);

            // Refresh technologies
            self::saveTechnologies($pdo, $id, $data);

            // Refresh gallery images
            self::saveProjectImages($pdo, $id, $data);

            // Refresh funding applications
            self::saveProjectFundings($pdo, $id, $data);

            // Refresh team members (Keep leader, replace members)
            $delMembers = $pdo->prepare("DELETE FROM project_members WHERE project_id = ? AND member_role != 'Leader'");
            $delMembers->execute([$id]);

            $insMember = $pdo->prepare("
                INSERT INTO project_members (project_id, student_name, student_id_number, student_email, member_role)
                VALUES (?, ?, ?, ?, 'Member')
            ");
            foreach ($members as $m) {
                if (!empty($m['student_name'])) {
                    $insMember->execute([
                        $id,
                        trim($m['student_name']),
                        strtoupper(trim($m['student_id_number'] ?? '')),
                        trim($m['student_email'] ?? '')
                    ]);
                }
            }

            $pdo->commit();

            $fetch = $pdo->prepare("SELECT * FROM projects WHERE id = ?");
            $fetch->execute([$id]);
            Response::json(self::formatProject($fetch->fetch(), $pdo, false));
        } catch (Exception $e) {
            $pdo->rollBack();
            Response::error("Project update failed: " . $e->getMessage(), 500);
        }
    }

    private static function saveProjectImages(PDO $pdo, int $projectId, array $data): void {
        $slotDefaults = [
            'slide_1'     => ['label' => 'Carousel Image 1', 'order' => 1],
            'slide_2'     => ['label' => 'Carousel Image 2', 'order' => 2],
            'slide_3'     => ['label' => 'Carousel Image 3', 'order' => 3],
            'slide_4'     => ['label' => 'Carousel Image 4', 'order' => 4],
            'slide_5'     => ['label' => 'Carousel Image 5', 'order' => 5],
            'title'       => ['label' => 'Title Image', 'order' => 1],
            'explanatory' => ['label' => 'Explanatory Diagram', 'order' => 2],
            'interface'   => ['label' => 'Interface Preview', 'order' => 3],
            'results'     => ['label' => 'Output & Results', 'order' => 4],
            'workflow'    => ['label' => 'Workflow & Testing', 'order' => 5],
        ];

        $images = $data['project_images'] ?? null;
        if (!is_array($images)) {
            if (!empty($data['title_image_url'])) {
                $images = [[
                    'slot'  => 'title',
                    'label' => 'Title Image',
                    'url'   => $data['title_image_url']
                ]];
            } else {
                return;
            }
        }

        $delImgs = $pdo->prepare("DELETE FROM project_images WHERE project_id = ?");
        $delImgs->execute([$projectId]);

        $insImg = $pdo->prepare("
            INSERT INTO project_images (project_id, image_slot, image_label, image_url, display_order)
            VALUES (?, ?, ?, ?, ?)
        ");

        $order = 1;
        $seenSlots = [];
        foreach ($images as $img) {
            $url = trim($img['url'] ?? '');
            if ($url === '') continue;

            $slot = strtolower(trim($img['slot'] ?? ('image_' . $order)));
            if (isset($seenSlots[$slot])) continue;
            $seenSlots[$slot] = true;

            $label = trim($img['label'] ?? ($slotDefaults[$slot]['label'] ?? 'Project Image'));
            $displayOrder = $slotDefaults[$slot]['order'] ?? $order;

            $insImg->execute([$projectId, $slot, $label, $url, $displayOrder]);
            $order++;
        }
    }

    private static function saveProjectFundings(PDO $pdo, int $projectId, array $data): void {
        if (!isset($data['project_fundings']) || !is_array($data['project_fundings'])) {
            return;
        }

        $delFund = $pdo->prepare("DELETE FROM project_fundings WHERE project_id = ?");
        $delFund->execute([$projectId]);

        $insFund = $pdo->prepare("
            INSERT INTO project_fundings (project_id, organization_name, application_url, screenshot_url, display_order)
            VALUES (?, ?, ?, ?, ?)
        ");

        $order = 1;
        foreach ($data['project_fundings'] as $f) {
            $org = trim($f['organization_name'] ?? '');
            $url = trim($f['application_url'] ?? '');
            $shot = trim($f['screenshot_url'] ?? '');
            if ($org === '' && $url === '' && $shot === '') {
                continue;
            }

            $insFund->execute([$projectId, $org, $url, $shot, $order]);
            $order++;
        }
    }

    private static function saveTechnologies(PDO $pdo, int $projectId, array $data): void {
        $delTech = $pdo->prepare("DELETE FROM project_technologies WHERE project_id = ?");
        $delTech->execute([$projectId]);

        $insPt = $pdo->prepare("INSERT INTO project_technologies (project_id, technology_id) VALUES (?, ?)");

        // 1. Direct IDs
        if (!empty($data['technology_ids']) && is_array($data['technology_ids'])) {
            foreach ($data['technology_ids'] as $tid) {
                $insPt->execute([$projectId, (int)$tid]);
            }
        }

        // 2. Custom string technologies
        $custom = $data['custom_technologies'] ?? [];
        if (is_string($custom)) {
            $custom = array_filter(array_map('trim', explode(',', $custom)));
        }

        $findTech = $pdo->prepare("SELECT id FROM technologies WHERE name = ?");
        $createTech = $pdo->prepare("INSERT INTO technologies (name, category) VALUES (?, 'Custom')");

        foreach ($custom as $techName) {
            $techName = trim($techName);
            if ($techName === '') continue;

            $findTech->execute([$techName]);
            $tid = $findTech->fetchColumn();
            if (!$tid) {
                $createTech->execute([$techName]);
                $tid = (int)$pdo->lastInsertId();
            }

            // Link
            $checkLinked = $pdo->prepare("SELECT id FROM project_technologies WHERE project_id = ? AND technology_id = ?");
            $checkLinked->execute([$projectId, $tid]);
            if (!$checkLinked->fetchColumn()) {
                $insPt->execute([$projectId, $tid]);
            }
        }
    }

    public static function uploadSrs(PDO $pdo, int $id): void {
        $user = Auth::requireAuth($pdo, ['student']);
        self::assertBeforeDeadline($pdo, $user);
        self::handleFileUpload($pdo, $id, (int)$user['id'], 'srs', []);
    }

    public static function uploadCode(PDO $pdo, int $id): void {
        $user = Auth::requireAuth($pdo, ['student']);
        self::assertBeforeDeadline($pdo, $user);
        self::handleFileUpload($pdo, $id, (int)$user['id'], 'source_code', []);
    }

    public static function uploadVideo(PDO $pdo, int $id): void {
        $user = Auth::requireAuth($pdo, ['student']);
        self::assertBeforeDeadline($pdo, $user);
        self::handleFileUpload($pdo, $id, (int)$user['id'], 'video', []);
    }

    private static function handleFileUpload(PDO $pdo, int $projectId, int $userId, string $fileType, array $allowedExts): void {
        $stmt = $pdo->prepare("SELECT * FROM projects WHERE id = ? AND student_owner_id = ?");
        $stmt->execute([$projectId, $userId]);
        $project = $stmt->fetch();

        if (!$project) {
            Response::notFound("Project not found.");
        }

        if ((bool)$project['is_locked']) {
            Response::error("Cannot upload files to a locked project.", 400);
        }

        if (empty($_FILES['file'])) {
            Response::error("No file was received in request payload.", 400);
        }

        $uploadErr = $_FILES['file']['error'];
        if ($uploadErr !== UPLOAD_ERR_OK) {
            $errMap = [
                UPLOAD_ERR_INI_SIZE   => "The uploaded file exceeds the server maximum upload limit (upload_max_filesize).",
                UPLOAD_ERR_FORM_SIZE  => "The uploaded file exceeds the MAX_FILE_SIZE directive.",
                UPLOAD_ERR_PARTIAL    => "The file was only partially uploaded.",
                UPLOAD_ERR_NO_FILE    => "No file was uploaded.",
                UPLOAD_ERR_NO_TMP_DIR => "Server is missing temporary upload directory.",
                UPLOAD_ERR_CANT_WRITE => "Failed to write file to disk on server.",
                UPLOAD_ERR_EXTENSION  => "A PHP extension stopped the file upload.",
            ];
            $msg = $errMap[$uploadErr] ?? "Upload error code: $uploadErr";
            Response::error("File upload failed: $msg", 400);
        }

        $file = $_FILES['file'];
        $rawExt = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $ext = preg_replace('/[^a-z0-9]/', '', $rawExt);
        if ($ext === '') {
            $ext = 'bin';
        }

        if (!empty($allowedExts) && !in_array($ext, $allowedExts, true)) {
            Response::error("Invalid file format. Allowed extensions: " . implode(', ', $allowedExts), 422);
        }

        $config = require dirname(__DIR__, 2) . '/config/config.php';
        $targetDir = match ($fileType) {
            'srs'   => $config['storage']['srs'],
            'video' => $config['storage']['videos'],
            default => $config['storage']['code'],
        };

        if (!is_dir($targetDir)) {
            @mkdir($targetDir, 0777, true);
        }
        @chmod($targetDir, 0777);

        $storedName = sprintf("%s_%s_%s.%s", $project['submission_code'], $fileType, time(), $ext);
        $targetPath = $targetDir . '/' . $storedName;

        if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
            Response::error("Failed to save uploaded file to storage.", 500);
        }

        // Delete previous file of same type
        $delOld = $pdo->prepare("SELECT storage_path FROM project_files WHERE project_id = ? AND file_type = ?");
        $delOld->execute([$projectId, $fileType]);
        while ($oldPath = $delOld->fetchColumn()) {
            if (file_exists($oldPath)) {
                @unlink($oldPath);
            }
        }
        $delRecord = $pdo->prepare("DELETE FROM project_files WHERE project_id = ? AND file_type = ?");
        $delRecord->execute([$projectId, $fileType]);

        // Insert new file record
        $ins = $pdo->prepare("
            INSERT INTO project_files (project_id, uploaded_by, file_type, original_filename, stored_filename, storage_path, mime_type, file_size)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $ins->execute([
            $projectId,
            $userId,
            $fileType,
            $file['name'],
            $storedName,
            $targetPath,
            $file['type'] ?: 'application/octet-stream',
            $file['size']
        ]);

        Response::json([
            'message'           => 'File uploaded successfully.',
            'original_filename' => $file['name'],
            'file_size'         => $file['size']
        ]);
    }

    public static function getFeedback(PDO $pdo, int $id): void {
        $user = Auth::requireAuth($pdo);
        $stmt = $pdo->prepare("SELECT * FROM project_reviews WHERE project_id = ?");
        $stmt->execute([$id]);
        $review = $stmt->fetch();
        Response::json($review ?: ['title_status' => 'Pending Approval', 'review_status' => 'Submitted', 'teacher_comments' => null]);
    }

    public static function getGrade(PDO $pdo, int $id): void {
        $user = Auth::requireAuth($pdo);
        $stmt = $pdo->prepare("SELECT * FROM evaluations WHERE project_id = ?");
        $stmt->execute([$id]);
        $eval = $stmt->fetch();
        if ($eval && $user['role'] === 'student') {
            $eval = [
                'id'                => (int)$eval['id'],
                'evaluator_name'    => 'Hassan Abbas',
                'overall_feedback'  => $eval['overall_feedback'],
                'evaluation_status' => $eval['evaluation_status'],
                'published_at'      => $eval['published_at'],
            ];
        }
        Response::json($eval ?: null);
    }

    public static function getDashboard(PDO $pdo): void {
        $user = Auth::requireAuth($pdo, ['student']);
        $userId = (int)$user['id'];

        $total = $pdo->prepare("SELECT COUNT(*) FROM projects WHERE student_owner_id = ?");
        $total->execute([$userId]);

        $pending = $pdo->prepare("
            SELECT COUNT(*) FROM projects p
            JOIN project_reviews pr ON pr.project_id = p.id
            WHERE p.student_owner_id = ? AND pr.review_status IN ('Submitted', 'Under Review')
        ");
        $pending->execute([$userId]);

        $approved = $pdo->prepare("
            SELECT COUNT(*) FROM projects p
            JOIN project_reviews pr ON pr.project_id = p.id
            WHERE p.student_owner_id = ? AND pr.review_status = 'Approved'
        ");
        $approved->execute([$userId]);

        $completed = $pdo->prepare("
            SELECT COUNT(*) FROM projects p
            JOIN evaluations e ON e.project_id = p.id
            WHERE p.student_owner_id = ? AND e.evaluation_status = 'Published'
        ");
        $completed->execute([$userId]);

        Response::json([
            'total_projects'        => (int)$total->fetchColumn(),
            'pending_reviews'       => (int)$pending->fetchColumn(),
            'approved_projects'     => (int)$approved->fetchColumn(),
            'completed_evaluations' => (int)$completed->fetchColumn(),
        ]);
    }
}

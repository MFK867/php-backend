<?php
// =======================================================
// Project Directory & Showcase Controller
// =======================================================

class ShowcaseController {
    public static function getProjects(PDO $pdo): void {
        Auth::requireAuth($pdo);

        $search = trim($_GET['search'] ?? '');
        $section = strtoupper(trim($_GET['section'] ?? ''));
        $sort = strtolower(trim($_GET['sort'] ?? 'newest'));
        $deptId = isset($_GET['department_id']) && !empty($_GET['department_id']) ? (int)$_GET['department_id'] : null;

        $sql = "
            SELECT p.*
            FROM projects p
            JOIN users u ON u.id = p.student_owner_id
            LEFT JOIN student_profiles sp ON sp.user_id = u.id
            WHERE 1=1
        ";
        $params = [];

        if ($search !== '') {
            $sql .= " AND (
                p.project_title LIKE ? OR
                p.submission_code LIKE ? OR
                u.name LIKE ? OR
                sp.student_id LIKE ? OR
                sp.section LIKE ?
            )";
            $term = "%$search%";
            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
        }

        if (in_array($section, ['5A', '5B', '5C', 'A', 'B', 'C'], true)) {
            $norm = Auth::normalizeSection($section);
            $short = substr($norm, -1); // 'A', 'B', 'C'
            $sql .= " AND UPPER(COALESCE(sp.section, '5A')) IN (?, ?)";
            $params[] = $norm;
            $params[] = $short;
        } elseif ($deptId) {
            $sql .= " AND sp.department_id = ?";
            $params[] = $deptId;
        }

        $sectionOrderExpr = "CASE UPPER(COALESCE(sp.section, '5A')) WHEN 'A' THEN '5A' WHEN 'B' THEN '5B' WHEN 'C' THEN '5C' ELSE UPPER(COALESCE(sp.section, '5A')) END";

        if ($sort === 'section_asc') {
            $sql .= " ORDER BY $sectionOrderExpr ASC, p.id DESC";
        } elseif ($sort === 'section_desc') {
            $sql .= " ORDER BY $sectionOrderExpr DESC, p.id DESC";
        } elseif ($sort === 'oldest') {
            $sql .= " ORDER BY p.id ASC";
        } else {
            $sql .= " ORDER BY p.id DESC";
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $projects = $stmt->fetchAll();

        $result = [];
        foreach ($projects as $p) {
            $result[] = StudentController::formatProject($p, $pdo);
        }

        Response::json($result);
    }

    public static function getProjectDetail(PDO $pdo, int $id): void {
        Auth::requireAuth($pdo);

        $stmt = $pdo->prepare("SELECT * FROM projects WHERE id = ?");
        $stmt->execute([$id]);
        $project = $stmt->fetch();

        if (!$project) {
            Response::notFound("Showcase project not found.");
        }

        Response::json(StudentController::formatProject($project, $pdo));
    }
}

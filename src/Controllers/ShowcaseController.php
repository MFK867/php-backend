<?php
// =======================================================
// Public Project Directory & Showcase Controller
// Accessible without authentication on Homepage
// =======================================================

class ShowcaseController {
    private static function formatPublicProject(array $full): array {
        return [
            'id'              => $full['id'],
            'project_title'   => $full['project_title'],
            'short_description' => $full['short_description'],
            'title_image_url' => $full['title_image_url'],
            'project_images'  => array_slice($full['project_images'] ?? [], 0, 5),
            'video_url'       => $full['video_url'] ?? null,
            'video_file'      => $full['video_file'] ? [
                'id'                => $full['video_file']['id'],
                'original_filename' => $full['video_file']['original_filename'],
                'mime_type'         => $full['video_file']['mime_type'],
            ] : null,
            'student_profile' => [
                'section' => $full['student_profile']['section'] ?? '5A',
            ],
            'created_at'      => $full['created_at'],
        ];
    }

    public static function getProjects(PDO $pdo): void {
        $search = trim($_GET['search'] ?? '');
        $section = strtoupper(trim($_GET['section'] ?? ''));
        $sort = strtolower(trim($_GET['sort'] ?? 'section_asc'));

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
                p.short_description LIKE ? OR
                sp.section LIKE ?
            )";
            $term = "%$search%";
            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
        }

        if (in_array($section, ['5A', '5B', '5C', 'A', 'B', 'C'], true)) {
            $norm = Auth::normalizeSection($section);
            $short = substr($norm, -1);
            $sql .= " AND UPPER(COALESCE(sp.section, '5A')) IN (?, ?)";
            $params[] = $norm;
            $params[] = $short;
        }

        $sectionOrderExpr = "CASE UPPER(COALESCE(sp.section, '5A')) WHEN 'A' THEN '5A' WHEN 'B' THEN '5B' WHEN 'C' THEN '5C' ELSE UPPER(COALESCE(sp.section, '5A')) END";

        if ($sort === 'section_desc') {
            $sql .= " ORDER BY $sectionOrderExpr DESC, p.id DESC";
        } elseif ($sort === 'oldest') {
            $sql .= " ORDER BY p.id ASC";
        } elseif ($sort === 'newest') {
            $sql .= " ORDER BY p.id DESC";
        } else {
            $sql .= " ORDER BY $sectionOrderExpr ASC, p.id DESC";
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $projects = $stmt->fetchAll();

        $result = [];
        foreach ($projects as $p) {
            $full = StudentController::formatProject($p, $pdo);
            $result[] = self::formatPublicProject($full);
        }

        Response::json($result);
    }

    public static function getProjectDetail(PDO $pdo, int $id): void {
        $stmt = $pdo->prepare("SELECT * FROM projects WHERE id = ?");
        $stmt->execute([$id]);
        $project = $stmt->fetch();

        if (!$project) {
            Response::notFound("Showcase project not found.");
        }

        $full = StudentController::formatProject($project, $pdo);
        Response::json(self::formatPublicProject($full));
    }
}

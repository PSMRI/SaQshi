<?php

/*!
 * ==========================================================
 * SaQshi Open Source
 * State Monitoring Services
 * StateDashboardService.php
 * Version 1.0.0 | Updated 2026-07-10
 * ==========================================================
 */

require_once __DIR__ . '/CertificationService.php';
require_once __DIR__ . '/CertificationExpiryService.php';
require_once __DIR__ . '/PerformanceService.php';
require_once __DIR__ . '/../core/FrameworkEngine.php';
require_once __DIR__ . '/../core/Crypto.php';

/**
 * Provides state dashboard service behavior for SaQshi API workflows.
 */
class StateDashboardService
{
    /**
     * Handles require state role processing for this API workflow.
     */
    public static function requireStateRole(): void
    {
        if (!in_array((int)SessionManager::roleId(), [4, 5, 8, 9], true)) {
            Response::forbidden('Monitoring is available only for active State, Regional, District or Block role users.');
        }
    }

    /**
     * Handles apply monitoring scope processing for this API workflow.
     */
    public static function applyMonitoringScope(array $filters): array
    {
        $roleId = (int)SessionManager::roleId();
        $user = SessionManager::user();
        $scope = self::monitoringScopeForUser($user);

        if ($roleId === 9) {
            $filters['_scope_level'] = 'STATE';
            $filters['_scope_label'] = 'State';
            return $filters;
        }

        if (($scope['level'] ?? '') === 'REGIONAL') {
            $filters['division'] = (string)$scope['division'];
        } elseif (($scope['level'] ?? '') === 'DISTRICT') {
            $filters['district'] = (string)$scope['district'];
        } elseif (($scope['level'] ?? '') === 'BLOCK') {
            $filters['district'] = (string)$scope['district'];
            $filters['block'] = (string)$scope['block'];
        } else {
            $filters['district'] = '__NO_MONITORING_SCOPE__';
        }

        $filters['_scope_level'] = (string)($scope['level'] ?? 'UNKNOWN');
        $filters['_scope_label'] = (string)($scope['label'] ?? 'Restricted');
        return $filters;
    }

    /**
     * Handles monitoring scope for user processing for this API workflow.
     */
    private static function monitoringScopeForUser(array $user): array
    {
        $roleId = (int)($user['role_id'] ?? 0);

        if ($roleId === 9) {
            return ['level' => 'STATE', 'label' => 'State'];
        }

        $divisionId = (int)($user['division_id'] ?? 0);
        $districtId = (int)($user['dist_id'] ?? 0);
        $blockId = (int)($user['block_id'] ?? 0);

        $matchedDivision = '';
        $matchedDistrict = '';
        $matchedBlock = '';

        foreach (self::facilitiesFromJson() as $facility) {
            if ($roleId === 5 && $divisionId > 0 && (int)($facility['division_id'] ?? 0) === $divisionId) {
                $matchedDivision = (string)($facility['division'] ?? '');
                break;
            }

            if ($roleId === 4 && $districtId > 0 && (int)($facility['dist_id'] ?? 0) === $districtId) {
                $matchedDistrict = (string)($facility['Dist_Name'] ?? '');
                break;
            }

            if ($roleId === 8 && $blockId > 0 && (int)($facility['block_id'] ?? 0) === $blockId) {
                $matchedDistrict = (string)($facility['Dist_Name'] ?? '');
                $matchedBlock = (string)($facility['Block_Name'] ?? '');
                break;
            }
        }

        if ($roleId === 5 && $matchedDivision !== '') {
            return ['level' => 'REGIONAL', 'label' => $matchedDivision, 'division' => $matchedDivision];
        }

        if ($roleId === 4 && $matchedDistrict !== '') {
            return ['level' => 'DISTRICT', 'label' => $matchedDistrict, 'district' => $matchedDistrict];
        }

        if ($roleId === 8 && $matchedBlock !== '') {
            return ['level' => 'BLOCK', 'label' => $matchedBlock, 'district' => $matchedDistrict, 'block' => $matchedBlock];
        }

        return ['level' => 'UNKNOWN', 'label' => 'Restricted'];
    }

    /**
     * Handles dashboard processing for this API workflow.
     */
    public static function dashboard(mysqli $con, array $filters = []): array
    {
        return [
            'filters' => self::normalizeFilters($filters),
            'facility_category' => self::safeSection('facility_category', fn() => self::facilityCategory($con, $filters), ['total_facilities' => 0, 'facility_types' => [], 'districts' => []]),
            'certification_summary' => self::safeSection('certification_summary', fn() => self::certificationSummary($con, $filters), ['total' => 0, 'status' => [], 'map_points' => []]),
            'assessment_summary' => self::safeSection('assessment_summary', fn() => self::assessmentProgress($con, $filters, true), ['total' => 0, 'active' => 0, 'completed' => 0, 'cancelled' => 0, 'facilities_with_assessment' => 0, 'facilities_without_assessment' => 0]),
            'latest_completed_score_bands' => self::safeSection('latest_completed_score_bands', fn() => self::latestCompletedScoreBands($con, $filters), ['scored_facilities' => 0, 'below_60' => 0, 'from_60_to_below_80' => 0, 'at_or_above_80' => 0]),
            'cqi_summary' => self::safeSection('cqi_summary', fn() => self::cqiSummary($con, $filters), ['total_action_plans' => 0, 'completed' => 0, 'pending' => 0, 'overdue' => 0, 'rows' => []]),
            'performance_summary' => self::safeSection('performance_summary', fn() => self::performanceSummary($con, $filters), ['months' => [], 'kpi_submitted' => 0, 'outcome_submitted' => 0]),
            'current_month_status' => self::safeSection('current_month_status', fn() => self::currentMonthStatus($con, $filters), ['month' => (int)date('n'), 'year' => (int)date('Y'), 'assessment' => [], 'performance' => []]),
            'attention' => self::safeSection('attention', fn() => self::latestAssessmentAttention($con, $filters)['rows'] ?? [], [])
        ];
    }

    /**
     * Handles safe section processing for this API workflow.
     */
    private static function safeSection(string $section, callable $callback, array $fallback): array
    {
        try {
            return $callback();
        } catch (Throwable $e) {
            if (class_exists('ErrorHandler')) {
                ErrorHandler::log('State dashboard section failed: ' . $section, [
                    'error' => $e->getMessage()
                ]);
            }

            $fallback['_error'] = 'Unable to load ' . str_replace('_', ' ', $section) . ' right now.';
            return $fallback;
        }
    }

    /**
     * Handles facility category processing for this API workflow.
     */
    public static function facilityCategory(mysqli $con, array $filters = []): array
    {
        $facilities = self::filteredFacilities($filters);
        $total = count($facilities);
        $typeCounts = [];
        $completedTypeCounts = [];
        $districtCounts = [];

        // Count a facility once when it has at least one completed assessment.
        // The facility master remains the denominator so types with no completed
        // assessments are still visible on the dashboard.
        $facilityTypeMap = self::facilityTypeMap();
        foreach (self::rows($con, "
            SELECT f.Health_facilty_type AS facility_type_id, COUNT(DISTINCT a.fac_id_fk) AS completed_count
            FROM assessment_master a
            INNER JOIN facilities f ON f.fac_id = a.fac_id_fk
            WHERE UPPER(COALESCE(a.status, '')) = 'COMPLETED'
            GROUP BY f.Health_facilty_type
        ") as $assessment) {
            $facilityTypeId = (int)($assessment['facility_type_id'] ?? 0);
            $type = $facilityTypeMap[$facilityTypeId] ?? ('Facility type ' . $facilityTypeId);
            $completedTypeCounts[$type] = (int)($assessment['completed_count'] ?? 0);
        }

        foreach ($facilities as $facility) {
            $type = self::facilityTypeLabel($facility);
            $type = $type !== '' ? $type : 'Unknown';
            $district = trim((string)($facility['Dist_Name'] ?? $facility['district'] ?? 'Unknown'));
            $block = trim((string)($facility['Block_Name'] ?? $facility['block'] ?? 'Unknown'));

            $typeCounts[$type] = ($typeCounts[$type] ?? 0) + 1;
            $districtName = $district !== '' ? $district : 'Unknown';
            $blockName = $block !== '' ? $block : 'Unknown';

            if (!isset($districtCounts[$districtName])) {
                $districtCounts[$districtName] = [
                    'count' => 0,
                    'blocks' => []
                ];
            }
            if (!isset($districtCounts[$districtName]['blocks'][$blockName])) {
                $districtCounts[$districtName]['blocks'][$blockName] = [
                    'count' => 0,
                    'facility_types' => []
                ];
            }

            $districtCounts[$districtName]['count']++;
            $districtCounts[$districtName]['blocks'][$blockName]['count']++;
            $districtCounts[$districtName]['blocks'][$blockName]['facility_types'][$type] =
                ($districtCounts[$districtName]['blocks'][$blockName]['facility_types'][$type] ?? 0) + 1;
        }

        arsort($typeCounts);
        uasort($districtCounts, fn($a, $b) => ($b['count'] <=> $a['count']));

        $facilityTypes = [];
        foreach ($typeCounts as $type => $count) {
            $facilityTypes[] = [
                'facility_type' => $type,
                'count' => $count,
                'percentage' => self::percent((float)$count, (float)$total),
                'completed_assessments' => (int)($completedTypeCounts[$type] ?? 0),
                'completion_percentage' => self::percent((float)($completedTypeCounts[$type] ?? 0), (float)$count)
            ];
        }

        $districts = [];
        foreach ($districtCounts as $district => $details) {
            $blocks = [];
            uasort($details['blocks'], fn($a, $b) => ($b['count'] <=> $a['count']));

            foreach ($details['blocks'] as $block => $blockDetails) {
                arsort($blockDetails['facility_types']);
                $blockTypes = [];

                foreach ($blockDetails['facility_types'] as $type => $count) {
                    $blockTypes[] = [
                        'facility_type' => $type,
                        'count' => (int)$count
                    ];
                }

                $blocks[] = [
                    'block' => $block,
                    'count' => (int)$blockDetails['count'],
                    'facility_types' => $blockTypes
                ];
            }

            $districts[] = [
                'district' => $district,
                'count' => (int)$details['count'],
                'percentage' => self::percent((float)$details['count'], (float)$total),
                'blocks' => $blocks
            ];
        }

        return [
            'total_facilities' => (int)$total,
            'facility_types' => $facilityTypes,
            'districts' => $districts
        ];
    }

    /**
     * Handles facility type label processing for this API workflow.
     */
    private static function facilityTypeLabel(array $facility): string
    {
        $direct = trim((string)(
            $facility['facilities_type'] ??
            $facility['facility_type_name'] ??
            $facility['facility_type'] ??
            ''
        ));

        if ($direct !== '' && !ctype_digit($direct)) {
            return $direct;
        }

        $typeId = (int)($facility['Health_facilty_type'] ?? $facility['fac_type_id'] ?? $direct);
        $typeMap = self::facilityTypeMap();

        if ($typeId > 0 && isset($typeMap[$typeId])) {
            return $typeMap[$typeId];
        }

        return $direct !== '' ? $direct : 'Unknown';
    }

    /**
     * Handles facility type map processing for this API workflow.
     */
    private static function facilityTypeMap(): array
    {
        static $map = null;

        if ($map !== null) {
            return $map;
        }

        $map = [];
        $path = __DIR__ . '/../config/masters/facility_types.json';

        if (!is_file($path)) {
            return $map;
        }

        $rows = json_decode((string)file_get_contents($path), true);
        if (!is_array($rows)) {
            return $map;
        }

        foreach ($rows as $row) {
            $id = (int)($row['fac_type_id'] ?? 0);
            if ($id <= 0) {
                continue;
            }

            // `fac` is an abbreviated assessment label (for example HWC),
            // while facility master data and the dashboard use
            // `facilities_type` (AAM-SC).  Completion counts are keyed by
            // this map, so use the same canonical label as the denominator.
            $label = trim((string)($row['facilities_type'] ?? $row['fac'] ?? ''));
            if ($label !== '') {
                $map[$id] = $label;
            }
        }

        return $map;
    }

    /**
     * Handles certification summary processing for this API workflow.
     */
    public static function certificationSummary(mysqli $con, array $filters = []): array
    {
        $facilities = self::filteredFacilities($filters);
        $allRows = !empty($filters['_all_facilities']);
        $page = max(1, (int)($filters['page'] ?? 1));
        $perPage = $allRows ? max(1, count($facilities)) : min(100, max(1, (int)($filters['per_page'] ?? 50)));
        $offset = ($page - 1) * $perPage;
        $search = strtolower(trim((string)($filters['search'] ?? '')));
        $statusFilter = strtoupper(trim((string)($filters['status'] ?? '')));
        $typeFilter = strtoupper(trim((string)($filters['certification_type'] ?? '')));
        $facilitiesByNin = [];
        $facilitiesById = [];
        foreach ($facilities as $facility) {
            $nin = self::normalizeNin($facility['NIN_no'] ?? $facility['fac_nin'] ?? '');
            if ($nin !== '') {
                $facilitiesByNin[$nin] = $facility;
            }
            $id = (int)($facility['fac_id'] ?? 0);
            if ($id > 0) {
                $facilitiesById[$id] = $facility;
            }
        }

        // cert_details owns the current certification. History only proves the
        // progression/renewal timeline and must never override current data.
        $latestByKey = [];
        $historyLatestByKey = [];
        $stateHistoryByKey = [];
        $renewedByTypeByKey = [];
        $historyWarning = null;

        try {
            $hasHistoryTable = self::tableExists($con, 'certification_history');
        } catch (Throwable $e) {
            $hasHistoryTable = false;
            $historyWarning = $e->getMessage();
        }

        if ($hasHistoryTable) {
            try {
                $historyRows = self::rows($con, "
                    SELECT
                        history_id,
                        certification_id,
                        fac_id_fk,
                        fac_nin,
                        old_data_json,
                        new_data_json,
                        action_type,
                        action_by,
                        action_on
                    FROM certification_history
                    ORDER BY history_id DESC
                    LIMIT 5000
                ");

                $historyByKey = [];
                foreach ($historyRows as $row) {
                    $nin = self::normalizeNin($row['fac_nin'] ?? '');
                    $facId = (int)($row['fac_id_fk'] ?? 0);
                    $keys = [];
                    if ($nin !== '') $keys[] = 'NIN:' . $nin;
                    if ($facId > 0) $keys[] = 'FAC:' . $facId;
                    foreach ($keys as $key) {
                        if (!isset($historyLatestByKey[$key])) {
                            $historyLatestByKey[$key] = $row;
                        }
                        $historyByKey[$key][] = $row;
                    }
                }
                foreach ($historyByKey as $key => $historyItems) {
                    $seenCertificationTypes = [];
                    foreach (array_reverse($historyItems) as $historyItem) {
                        $historyPayload = self::decodeJsonObject($historyItem['new_data_json'] ?? '');
                        $historyRaw = isset($historyPayload['raw']) && is_array($historyPayload['raw']) ? $historyPayload['raw'] : [];
                        $historyType = self::normalizeCertificationType((string)($historyPayload['certification_type'] ?? $historyPayload['cert_type'] ?? $historyRaw['cert_type'] ?? ''));
                        $historyStatus = self::certStatusFromPayload($historyPayload);
                        if ($historyType === 'STATE') {
                            $stateHistoryByKey[$key] = true;
                        }
                        if (in_array($historyType, ['NATIONAL', 'NATIONAL_CONDITIONALITY', 'STATE'], true)
                            && in_array($historyStatus, ['CERTIFIED', 'CONDITIONAL', 'EXPIRED', 'EXPIRING SOON'], true)) {
                            if (!empty($seenCertificationTypes[$historyType])
                                && in_array($historyStatus, ['CERTIFIED', 'CONDITIONAL'], true)) {
                                $renewedByTypeByKey[$key][$historyType] = true;
                            }
                            $seenCertificationTypes[$historyType] = true;
                        }
                    }
                }
            } catch (Throwable $e) {
                $latestByKey = [];
                $historyWarning = $e->getMessage();

                if (class_exists('ErrorHandler')) {
                    ErrorHandler::log('State certification history query failed', [
                        'error' => $e->getMessage()
                    ]);
                }
            }
        }

        // Migration imports are stored in cert_details. Use them when the facility
        // has no newer state-managed history record yet.
        if (self::tableExists($con, 'cert_details')) {
            try {
                $importedRows = self::rows($con, '
                    SELECT id, fac_id, fac_nin, cert_type, cert_detailscol, cert_issue,
                           validity, score, Cert_status, ass_mod, date_of_ass, applied_date
                    FROM cert_details
                    ORDER BY id DESC
                ');
                foreach ($importedRows as $imported) {
                    $nin = self::normalizeNin($imported['fac_nin'] ?? '');
                    $facId = (int)($imported['fac_id'] ?? 0);
                    $keys = [];
                    if ($nin !== '') $keys[] = 'NIN:' . $nin;
                    if ($facId > 0) $keys[] = 'FAC:' . $facId;
                    if (!$keys) {
                        continue;
                    }
                    $alreadyMapped = false;
                    foreach ($keys as $key) {
                        if (isset($latestByKey[$key])) {
                            $alreadyMapped = true;
                            break;
                        }
                    }
                    if ($alreadyMapped) continue;
                    $record = [
                        'certification_id' => (int)($imported['id'] ?? 0),
                        'fac_id_fk' => $facId,
                        'fac_nin' => $nin,
                        'new_data_json' => json_encode([
                            'certification_id' => (int)($imported['id'] ?? 0),
                            'fac_id' => $facId,
                            'fac_nin' => $nin,
                            'Cert_status' => $imported['Cert_status'] ?? '',
                            'cert_type' => $imported['cert_type'] ?? '',
                            'ass_mod' => $imported['ass_mod'] ?? '',
                            'date_of_ass' => $imported['date_of_ass'] ?? null,
                            'applied_date' => $imported['applied_date'] ?? null,
                            'cert_issue' => $imported['cert_issue'] ?? null,
                            'validity' => $imported['validity'] ?? null,
                            'score' => $imported['score'] ?? null,
                            'cert_detailscol' => $imported['cert_detailscol'] ?? null
                        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'action_type' => 'CERTIFICATION_IMPORT',
                        'action_on' => null
                    ];
                    foreach ($keys as $key) $latestByKey[$key] = $record;
                }
            } catch (Throwable $e) {
                $historyWarning = $historyWarning ?: $e->getMessage();
            }
        }

        // History remains a fallback only for legacy facilities without a
        // cert_details row. It cannot replace a current State/National record.
        foreach ($historyLatestByKey as $key => $historyRow) {
            if (!isset($latestByKey[$key])) {
                $latestByKey[$key] = $historyRow;
            }
        }

        $statusCounts = [];
        $typeCounts = [];
        $facilityTypeCounts = [];
        $renewedByType = [
            'national' => 0,
            'state' => 0
        ];
        $viewBy = strtoupper(trim((string)($filters['view_by'] ?? 'DIVISION')));
        if (!in_array($viewBy, ['DIVISION', 'DISTRICT', 'BLOCK', 'FACILITY_TYPE'], true)) $viewBy = 'DIVISION';
        $breakdown = [];
        $allFacilities = self::facilitiesFromJson();
        $selectedDivision = trim((string)($filters['division'] ?? ''));
        $selectedDistrict = trim((string)($filters['district'] ?? ''));
        $divisionOptions = [];
        $districtOptions = [];
        $blockOptions = [];
        foreach ($allFacilities as $filterFacility) {
            $divisionName = trim((string)($filterFacility['division'] ?? ''));
            $districtName = trim((string)($filterFacility['Dist_Name'] ?? $filterFacility['district'] ?? ''));
            $blockName = trim((string)($filterFacility['Block_Name'] ?? $filterFacility['block'] ?? ''));
            if ($divisionName !== '') $divisionOptions[$divisionName] = $divisionName;
            if ($districtName !== '' && ($selectedDivision === '' || strcasecmp($divisionName, $selectedDivision) === 0)) $districtOptions[$districtName] = $districtName;
            if ($blockName !== ''
                && ($selectedDivision === '' || strcasecmp($divisionName, $selectedDivision) === 0)
                && ($selectedDistrict === '' || strcasecmp($districtName, $selectedDistrict) === 0)) $blockOptions[$blockName] = $blockName;
        }
        natcasesort($divisionOptions);
        natcasesort($districtOptions);
        natcasesort($blockOptions);
        $points = [];
        $facilityRows = [];
        $matchedRows = 0;
        $upgradedFromStateCount = 0;

        foreach ($facilities as $facility) {
            $facId = (int)($facility['fac_id'] ?? 0);
            $nin = self::normalizeNin($facility['NIN_no'] ?? $facility['nin_no'] ?? '');
            $history = $latestByKey['NIN:' . $nin] ?? $latestByKey['FAC:' . $facId] ?? null;
            $payload = $history ? self::decodeJsonObject($history['new_data_json'] ?? '') : [];
            $status = self::certStatusFromPayload($payload);
            $raw = isset($payload['raw']) && is_array($payload['raw']) ? $payload['raw'] : [];

            $row = [
                'fac_id' => $facId,
                'fac_name' => (string)($facility['fac_name'] ?? ''),
                'lat' => $facility['lat'] ?? null,
                'longit' => $facility['longit'] ?? $facility['longi'] ?? null,
                'district' => (string)($facility['Dist_Name'] ?? $facility['district'] ?? ''),
                'block' => (string)($facility['Block_Name'] ?? ''),
                'division' => (string)($facility['division'] ?? ''),
                'facility_type' => (string)($facility['facilities_type'] ?? $facility['facility_type'] ?? ''),
                'fac_nin' => $nin,
                'status' => $status,
                'certification_type' => self::normalizeCertificationType((string)($payload['certification_type'] ?? $payload['cert_type'] ?? $raw['cert_type'] ?? '')),
                'assessment_mode' => strtoupper((string)($payload['assessment_mode'] ?? $payload['ass_mod'] ?? $raw['ass_mod'] ?? '')),
                'certification_date' => $payload['certification_date'] ?? $payload['date_of_ass'] ?? $raw['date_of_ass'] ?? null,
                'applied_date' => $payload['applied_date'] ?? $raw['applied_date'] ?? null,
                'valid_from' => $payload['valid_from'] ?? $payload['cert_issue'] ?? $raw['cert_issue'] ?? null,
                'valid_to' => $payload['valid_to'] ?? $payload['validity'] ?? $raw['validity'] ?? null,
                'renewal_status' => $payload['renewal_status'] ?? null,
                'score' => isset($payload['score']) ? (float)$payload['score'] : null,
                'remarks' => $payload['remarks'] ?? $payload['cert_detailscol'] ?? $raw['cert_detailscol'] ?? null,
                'last_action' => $history['action_type'] ?? null,
                'last_updated_on' => $history['action_on'] ?? null
            ];
            if (!empty($row['valid_to'])) {
                try {
                    $row['renewal_status'] = CertificationExpiryService::renewalStatus((string)$row['valid_to']);
                } catch (Throwable $e) {
                    // Keep the stored value when an imported expiry date cannot be parsed.
                }
            }
            $matchesSummary = self::certificationRowMatches($row, '', $statusFilter, $typeFilter);
            if (!$matchesSummary) {
                $points[] = $row;
                continue;
            }

            $statusCounts[$status] = ($statusCounts[$status] ?? 0) + 1;
            $type = $row['certification_type'] !== '' ? $row['certification_type'] : 'UNSPECIFIED';
            $hasCertification = in_array($row['status'], ['CERTIFIED', 'CONDITIONAL'], true);
            $facilityType = $row['facility_type'] !== '' ? $row['facility_type'] : 'Unspecified facility type';
            if (!isset($facilityTypeCounts[$facilityType])) $facilityTypeCounts[$facilityType] = ['total' => 0, 'national' => 0, 'conditionality' => 0, 'state' => 0, 'state_conditionality' => 0];
            $facilityTypeCounts[$facilityType]['total']++;
            if ($hasCertification && $row['status'] === 'CONDITIONAL') {
                if (in_array($type, ['NATIONAL', 'NATIONAL_CONDITIONALITY'], true)) {
                    $facilityTypeCounts[$facilityType]['conditionality']++;
                } else {
                    $facilityTypeCounts[$facilityType]['state_conditionality']++;
                }
            } elseif ($hasCertification && $type === 'NATIONAL') {
                $facilityTypeCounts[$facilityType]['national']++;
            } elseif ($hasCertification && $type === 'STATE') {
                $facilityTypeCounts[$facilityType]['state']++;
            }
            // Prefer NIN, but retain fac_id as a fallback. Some migrated rows
            // have a differently formatted/missing NIN while sharing fac_id.
            $historyKeys = [];
            if ($nin !== '') $historyKeys[] = 'NIN:' . $nin;
            if ($facId > 0) $historyKeys[] = 'FAC:' . $facId;
            $hasStateHistory = false;
            foreach ($historyKeys as $historyKey) {
                if (!empty($stateHistoryByKey[$historyKey])) {
                    $hasStateHistory = true;
                    break;
                }
            }
            if (in_array($type, ['NATIONAL', 'NATIONAL_CONDITIONALITY'], true)
                && $hasStateHistory) {
                $upgradedFromStateCount++;
            }
            $renewedGroup = in_array($type, ['NATIONAL', 'NATIONAL_CONDITIONALITY'], true) ? 'national' : ($type === 'STATE' ? 'state' : null);
            $hasRenewalHistory = false;
            foreach ($historyKeys as $historyKey) {
                if (!empty($renewedByTypeByKey[$historyKey][$type])) {
                    $hasRenewalHistory = true;
                    break;
                }
            }
            if ($hasCertification && $renewedGroup !== null && $hasRenewalHistory) {
                $renewedByType[$renewedGroup]++;
            }
            $typeCounts[$type] = ($typeCounts[$type] ?? 0) + 1;

            $group = match ($viewBy) {
                'DISTRICT' => $row['district'] ?: 'Unassigned district',
                'BLOCK' => $row['block'] ?: 'Unassigned block',
                'FACILITY_TYPE' => $row['facility_type'] ?: 'Unspecified facility type',
                default => $row['division'] ?: 'Unassigned division'
            };
            if (!isset($breakdown[$group])) $breakdown[$group] = ['label' => $group, 'total' => 0, 'certified' => 0, 'national' => 0, 'conditionality' => 0, 'state' => 0, 'state_conditionality' => 0];
            $breakdown[$group]['total']++;
            if ($hasCertification) {
                $breakdown[$group]['certified']++;
                if ($row['status'] === 'CONDITIONAL') {
                    if (in_array($type, ['NATIONAL', 'NATIONAL_CONDITIONALITY'], true)) {
                        $breakdown[$group]['conditionality']++;
                    } else {
                        $breakdown[$group]['state_conditionality']++;
                    }
                } elseif ($type === 'NATIONAL') {
                    $breakdown[$group]['national']++;
                } elseif ($type === 'STATE') {
                    $breakdown[$group]['state']++;
                }
            }

            if (self::certificationRowMatches($row, $search, $statusFilter, $typeFilter)) {
                if ($allRows || ($matchedRows >= $offset && count($facilityRows) < $perPage)) {
                    $facilityRows[] = $row;
                }
                $matchedRows++;
            }
            $points[] = $row;
        }

        arsort($statusCounts);
        $rows = [];
        foreach ($statusCounts as $status => $count) {
            $rows[] = [
                'status' => $status,
                'count' => $count,
                'percentage' => self::percent((float)$count, (float)count($facilities))
            ];
        }
        $types = [];
        foreach ($typeCounts as $type => $count) $types[] = ['type' => $type, 'count' => $count, 'percentage' => self::percent((float)$count, (float)count($facilities))];
        uasort($facilityTypeCounts, static fn(array $a, array $b): int => $b['total'] <=> $a['total']);
        $facilityTypes = [];
        foreach ($facilityTypeCounts as $facilityType => $counts) {
            $facilityTypes[] = [
                'type' => $facilityType,
                'count' => $counts['total'],
                'national' => $counts['national'],
                'conditionality' => $counts['conditionality'],
                'state' => $counts['state'],
                'state_conditionality' => $counts['state_conditionality'],
                'certified' => $counts['national'] + $counts['conditionality'] + $counts['state'] + $counts['state_conditionality'],
                'completion_percentage' => self::percent((float)($counts['national'] + $counts['conditionality'] + $counts['state'] + $counts['state_conditionality']), (float)$counts['total'])
            ];
        }
        $breakdownRows = array_values($breakdown);
        foreach ($breakdownRows as &$breakdownRow) $breakdownRow['completion_percentage'] = self::percent((float)$breakdownRow['certified'], (float)$breakdownRow['total']);
        unset($breakdownRow);
        usort($breakdownRows, static fn(array $a, array $b): int => $b['certified'] <=> $a['certified']);
        $mix = ['national' => 0, 'conditionality' => 0, 'state' => 0, 'state_conditionality' => 0];
        foreach ($breakdownRows as $breakdownRow) {
            $mix['national'] += (int)$breakdownRow['national'];
            $mix['conditionality'] += (int)$breakdownRow['conditionality'];
            $mix['state'] += (int)$breakdownRow['state'];
            $mix['state_conditionality'] += (int)$breakdownRow['state_conditionality'];
        }

        $response = [
            'total' => array_sum(array_values($statusCounts)),
            'status' => $rows,
            'types' => $types,
            'facility_types' => $facilityTypes,
            'mix' => $mix,
            'renewed_by_type' => $renewedByType,
            'upgraded_from_state_to_national' => $upgradedFromStateCount,
            'breakdown' => $breakdownRows,
            'view_by' => $viewBy,
            'filter_options' => [
                'divisions' => array_values($divisionOptions),
                'districts' => array_values($districtOptions),
                'blocks' => array_values($blockOptions)
            ],
            'facilities' => $facilityRows,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total_rows' => $matchedRows,
                'total_pages' => max(1, (int)ceil($matchedRows / $perPage))
            ],
            'map_points' => array_slice($points, 0, 500)
        ];

        if ($historyWarning) {
            $response['_warning'] = 'Certification history could not be fully loaded. Showing facility list with available/default status.';
        }

        return $response;
    }

    /**
     * Handles certification row matches processing for this API workflow.
     */
    private static function normalizeCertificationType(string $type): string
    {
        $normalized = strtoupper(trim($type));
        $normalized = preg_replace('/[^A-Z0-9]+/', '_', $normalized) ?: '';
        $normalized = trim($normalized, '_');
        if (str_starts_with($normalized, 'NATIONAL') && str_contains($normalized, 'CONDITIONAL')) return 'NATIONAL_CONDITIONALITY';
        if (str_starts_with($normalized, 'NATIONAL')) return 'NATIONAL';
        if (str_starts_with($normalized, 'STATE')) return 'STATE';
        return $normalized;
    }

    private static function certificationRowMatches(array $row, string $search, string $statusFilter, string $typeFilter = ''): bool
    {
        if ($statusFilter !== '' && strtoupper((string)($row['status'] ?? '')) !== $statusFilter) {
            return false;
        }
        if ($typeFilter !== '' && strtoupper((string)($row['certification_type'] ?? '')) !== $typeFilter) return false;

        if ($search === '') {
            return true;
        }

        $haystack = strtolower(implode(' ', [
            $row['fac_name'] ?? '',
            $row['fac_nin'] ?? '',
            $row['division'] ?? '',
            $row['district'] ?? '',
            $row['block'] ?? '',
            $row['facility_type'] ?? '',
            $row['status'] ?? '',
            $row['renewal_status'] ?? ''
        ]));

        return str_contains($haystack, $search);
    }

    /**
     * Handles certification map processing for this API workflow.
     */
    public static function certificationMap(mysqli $con, array $filters = []): array
    {
        if (self::isEducationDomain()) {
            return self::educationGeoMap($con, $filters);
        }
        $filters['_all_facilities'] = true;
        $mapMode = strtolower(trim((string)($filters['map_mode'] ?? 'certification')));
        $mapMode = $mapMode === 'presence' ? 'presence' : 'certification';
        $summary = self::certificationSummary($con, $filters);
        $coordinates = self::facilityCoordinatesFromDb($con, $filters);
        $points = [];
        $statusCounts = [];
        $typeCounts = [
            'STATE' => 0,
            'NATIONAL' => 0,
            'UNKNOWN' => 0
        ];

        foreach (($summary['facilities'] ?? []) as $facility) {
            $facId = (int)($facility['fac_id'] ?? 0);
            $nin = self::normalizeNin($facility['fac_nin'] ?? $facility['NIN_no'] ?? '');
            $coordinate = $coordinates['id'][$facId] ?? ($nin !== '' ? ($coordinates['nin'][$nin] ?? null) : null);

            if (!$coordinate) {
                continue;
            }

            $status = self::normalizeCertStatus($facility['status'] ?? '') ?: 'NOT CERTIFIED';
            // Certification is deliberately restricted to certified facilities;
            // the facility-presence view shows every mapped health facility.
            if ($mapMode === 'certification' && $status !== 'CERTIFIED') {
                continue;
            }

            $certType = strtoupper(trim((string)($facility['certification_type'] ?? '')));
            $certType = in_array($certType, ['STATE', 'NATIONAL'], true) ? $certType : 'UNKNOWN';

            $lat = (float)$coordinate['lat'];
            $lng = (float)$coordinate['longit'];
            if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || ($lat == 0.0 && $lng == 0.0)) {
                continue;
            }

            $statusCounts[$status] = ($statusCounts[$status] ?? 0) + 1;
            $typeCounts[$certType] = ($typeCounts[$certType] ?? 0) + 1;
            $points[] = [
                'fac_id' => $facId,
                'fac_name' => $facility['fac_name'] ?: ($coordinate['fac_name'] ?? ''),
                'fac_nin' => $nin,
                'facility_type' => $facility['facility_type'] ?: ($coordinate['facility_type'] ?? ''),
                'district' => $facility['district'] ?: ($coordinate['district'] ?? ''),
                'block' => $facility['block'] ?: ($coordinate['block'] ?? ''),
                'status' => $status,
                'score' => $facility['score'] ?? null,
                'certification_type' => $certType,
                'certification_date' => $facility['certification_date'] ?? null,
                'valid_to' => $facility['valid_to'] ?? null,
                'lat' => $lat,
                'longit' => $lng
            ];
        }

        return [
            'map_config' => self::mapConfig($filters),
            'status' => array_map(
                fn($status, $count) => ['status' => $status, 'count' => $count],
                array_keys($statusCounts),
                array_values($statusCounts)
            ),
            'certification_categories' => [
                ['type' => 'STATE', 'count' => $typeCounts['STATE'] ?? 0],
                ['type' => 'NATIONAL', 'count' => $typeCounts['NATIONAL'] ?? 0],
                ['type' => 'UNKNOWN', 'count' => $typeCounts['UNKNOWN'] ?? 0]
            ],
            'map_points' => $points,
            'map_mode' => $mapMode,
            'total_points' => count($points),
            'total_facilities' => $summary['total'] ?? 0
        ];
    }

    /** Education map: every school with a valid GPS location saved in DB. */
    private static function educationGeoMap(mysqli $con, array $filters = []): array
    {
        $mapMode = strtolower(trim((string)($filters['map_mode'] ?? 'facility')));
        $mapMode = $mapMode === 'domain' ? 'domain' : 'facility';
        $selectedDomain = trim((string)($filters['domain'] ?? ''));
        $where = self::facilityWhere($con, $filters);
        $rows = self::rows($con, "
            SELECT f.fac_id, f.NIN_no, f.fac_name, f.Dist_Name AS district, f.Block_Name AS block,
                   f.Health_facilty_type, f.lat, f.longit,
                   am.assessment_id, am.assessment_name, am.status AS assessment_status
            FROM facilities f
            LEFT JOIN assessment_master am ON am.assessment_id = (
                SELECT latest.assessment_id FROM assessment_master latest
                WHERE latest.fac_id_fk = f.fac_id AND UPPER(COALESCE(latest.status, '')) <> 'PENDING'
                ORDER BY latest.assessment_id DESC LIMIT 1
            )
            {$where['sql']} AND lat IS NOT NULL AND longit IS NOT NULL
            ORDER BY fac_name
        ", $where['types'], $where['params']);

        $points = []; $typeCounts = [];
        foreach ($rows as $row) {
            $lat = (float)($row['lat'] ?? 0); $lng = (float)($row['longit'] ?? 0);
            if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || ($lat == 0.0 && $lng == 0.0)) continue;
            $type = self::facilityTypeLabel($row) ?: 'Unknown';
            $typeCounts[$type] = ($typeCounts[$type] ?? 0) + 1;
            $points[] = [
                'fac_id' => (int)$row['fac_id'], 'fac_name' => (string)($row['fac_name'] ?? ''),
                'fac_nin' => self::normalizeNin($row['NIN_no'] ?? ''), 'facility_type' => $type,
                'district' => (string)($row['district'] ?? ''), 'block' => (string)($row['block'] ?? ''),
                'status' => 'GEO LOCATED', 'score' => null, 'certification_type' => 'SCHOOL',
                'assessment_id' => (int)($row['assessment_id'] ?? 0),
                'assessment_name' => (string)($row['assessment_name'] ?? ''),
                'assessment_status' => (string)($row['assessment_status'] ?? 'NOT STARTED'),
                'certification_date' => null, 'valid_to' => null, 'lat' => $lat, 'longit' => $lng
            ];
        }
        arsort($typeCounts);
        $domainOptions = self::educationDomainOptions();
        $districtScores = [];
        if ($mapMode === 'domain' && $selectedDomain !== '') {
            $scoreWhere = self::facilityWhere($con, $filters);
            $scoreFacilities = self::rows($con, "
                SELECT f.fac_id, f.Dist_Name AS district
                FROM facilities f
                {$scoreWhere['sql']}
            ", $scoreWhere['types'], $scoreWhere['params']);
            $districtScores = self::educationDistrictDomainScores($con, $scoreFacilities, $selectedDomain);
        }
        return [
            'map_config' => self::mapConfig($filters),
            'status' => $points ? [['status' => 'GEO LOCATED', 'count' => count($points)]] : [],
            'certification_categories' => array_map(fn($type, $count) => ['type' => $type, 'count' => $count], array_keys($typeCounts), array_values($typeCounts)),
            'map_points' => $mapMode === 'facility' ? array_slice($points, 0, 500) : [],
            'mode' => 'education_geo',
            'map_mode' => $mapMode,
            'selected_domain' => $selectedDomain,
            'domain_options' => $domainOptions,
            'district_domain_scores' => $districtScores
        ];
    }

    private static function educationDomainOptions(): array
    {
        $path = __DIR__ . '/../config/scoring/saqshi-education.json';
        $policy = is_file($path) ? json_decode((string)file_get_contents($path), true) : [];
        $domains = ['Overall'];
        foreach (($policy['domains'] ?? []) as $domain) {
            $name = preg_replace('/\s+/', ' ', trim((string)($domain['domain_name'] ?? '')));
            if ($name !== '') $domains[] = $name;
        }
        return $domains;
    }

    private static function educationDistrictDomainScores(mysqli $con, array $facilityRows, string $selectedDomain): array
    {
        $latestScores = self::latestCompletedFacilityScores($con);
        $selectedDomainKey = strtolower((string)preg_replace('/\s+/', ' ', trim($selectedDomain)));
        $districts = [];
        foreach ($facilityRows as $facility) {
            $district = trim((string)($facility['Dist_Name'] ?? $facility['district'] ?? ''));
            $facilityId = (int)($facility['fac_id'] ?? 0);
            if ($district === '' || $facilityId <= 0 || !isset($latestScores[$facilityId])) continue;
            if ($selectedDomainKey === 'overall') {
                $key = self::mapKey($district);
                if (!isset($districts[$key])) {
                    $districts[$key] = ['district' => $district, 'domain' => 'Overall', 'obtained_score' => 0.0, 'total_score' => 0.0, 'school_count' => 0];
                }
                $districts[$key]['obtained_score'] += (float)($latestScores[$facilityId]['obtained_score'] ?? 0);
                $districts[$key]['total_score'] += (float)($latestScores[$facilityId]['total_score'] ?? 0);
                $districts[$key]['school_count']++;
                continue;
            }
            foreach (($latestScores[$facilityId]['models'] ?? []) as $domain) {
                $domainKey = strtolower((string)preg_replace('/\s+/', ' ', trim((string)($domain['model_name'] ?? ''))));
                if ($domainKey !== $selectedDomainKey) continue;
                $key = self::mapKey($district);
                if (!isset($districts[$key])) {
                    $districts[$key] = ['district' => $district, 'domain' => $selectedDomain, 'obtained_score' => 0.0, 'total_score' => 0.0, 'school_count' => 0];
                }
                $districts[$key]['obtained_score'] += (float)($domain['obtained_score'] ?? 0);
                $districts[$key]['total_score'] += (float)($domain['total_score'] ?? 0);
                $districts[$key]['school_count']++;
                break;
            }
        }
        foreach ($districts as &$district) {
            $total = (float)$district['total_score'];
            $percentage = $total > 0 ? round(((float)$district['obtained_score'] / $total) * 100, 2) : 0.0;
            $district['percentage'] = $percentage;
            $district['category'] = self::configuredCategory('saqshi-education', $percentage);
            $district['obtained_score'] = round((float)$district['obtained_score'], 2);
            $district['total_score'] = round($total, 2);
        }
        unset($district);
        return array_values($districts);
    }

    /**
     * Handles update certification status processing for this API workflow.
     */
    public static function updateCertificationStatus(mysqli $con, array $payload): array
    {
        $facId = (int)($payload['fac_id'] ?? 0);
        $nin = self::normalizeNin($payload['fac_nin'] ?? $payload['nin_no'] ?? '');
        $status = self::normalizeCertStatus($payload['status'] ?? $payload['Cert_status'] ?? '');
        $remarks = trim((string)($payload['remarks'] ?? ''));
        $certificationType = strtoupper(trim((string)($payload['certification_type'] ?? $payload['cert_type'] ?? '')));
        $assessmentMode = strtoupper(trim((string)($payload['assessment_mode'] ?? $payload['ass_mod'] ?? '')));
        $certificationDate = self::dateOrEmpty($payload['certification_date'] ?? $payload['date_of_ass'] ?? '');
        $appliedDate = self::dateOrEmpty($payload['applied_date'] ?? '');
        $score = ($payload['score'] ?? '') !== '' && is_numeric($payload['score'])
            ? round((float)$payload['score'], 2)
            : null;
        $config = CertificationService::config();

        if ($facId <= 0 && $nin === '') {
            throw new InvalidArgumentException('Facility ID or NIN is required.');
        }

        if ($status === '') {
            throw new InvalidArgumentException('Certification status is required.');
        }

        if ($certificationType === '') {
            throw new InvalidArgumentException('Certification type is required.');
        }

        if (!in_array($certificationType, $config['types'] ?? [], true)) {
            throw new InvalidArgumentException('Certification type must be STATE or NATIONAL.');
        }

        if (!in_array($assessmentMode, $config['assessment_modes'] ?? [], true)) {
            throw new InvalidArgumentException('Assessment mode must be PHYSICAL or VIRTUAL.');
        }

        if ($certificationDate === '') {
            throw new InvalidArgumentException('Certification date is required.');
        }

        if ($certificationDate > date('Y-m-d')) {
            throw new InvalidArgumentException('Certification date cannot be a future date.');
        }

        if ($appliedDate !== '' && $appliedDate > $certificationDate) {
            throw new InvalidArgumentException('Applied date cannot be greater than certification date.');
        }

        if ($score === null || $score < 0 || $score > 100) {
            throw new InvalidArgumentException('Score must be between 0 and 100.');
        }

        $validity = CertificationExpiryService::calculateValidTo($status, $certificationDate, $config);
        $renewalStatus = CertificationExpiryService::renewalStatus($validity['valid_to'], (int)($config['renewal_due_days'] ?? 90));

        $facility = [];
        if ($facId > 0) {
            $facility = self::facilitiesById()[$facId] ?? [];
        }
        if (!$facility && $nin !== '') {
            foreach (self::facilitiesFromJson() as $candidate) {
                if (self::normalizeNin($candidate['NIN_no'] ?? $candidate['nin_no'] ?? '') === $nin) {
                    $facility = $candidate;
                    $facId = (int)($candidate['fac_id'] ?? 0);
                    break;
                }
            }
        }

        if (!$facility) {
            throw new InvalidArgumentException('Facility not found in facilities.json.');
        }

        $nin = $nin !== '' ? $nin : self::normalizeNin($facility['NIN_no'] ?? $facility['nin_no'] ?? '');
        $old = self::latestCertificationHistory($con, $facId, $nin);
        $oldPayload = $old ? self::decodeJsonObject($old['new_data_json'] ?? '') : null;
        $oldPayloadData = $oldPayload ?: [];
        $newPayload = array_merge($oldPayloadData, [
            'certification_id' => $oldPayloadData['certification_id'] ?? $old['certification_id'] ?? null,
            'fac_id' => $facId,
            'fac_nin' => $nin,
            'fac_name' => $facility['fac_name'] ?? '',
            'fac_type' => $facility['facilities_type'] ?? $facility['facility_type'] ?? '',
            'district' => $facility['Dist_Name'] ?? '',
            'block' => $facility['Block_Name'] ?? '',
            'facilities_type' => $facility['facilities_type'] ?? '',
            'Cert_status' => $status,
            'status' => $status,
            'certification_type' => $certificationType,
            'assessment_mode' => $assessmentMode,
            'ass_mod' => $assessmentMode,
            'certification_date' => $certificationDate,
            'applied_date' => $appliedDate !== '' ? $appliedDate : null,
            'date_of_ass' => $certificationDate,
            'validity_years' => $validity['validity_years'],
            'valid_from' => $validity['valid_from'],
            'valid_to' => $validity['valid_to'],
            'validity' => $validity['valid_to'],
            'renewal_status' => $renewalStatus,
            'score' => $score,
            'remarks' => $remarks,
            'updated_by_state_admin' => true,
            'updated_on' => date('Y-m-d H:i:s')
        ]);

        $stmt = $con->prepare("
            INSERT INTO certification_history
            (certification_id, fac_id_fk, fac_nin, old_data_json, new_data_json, action_type, action_by)
            VALUES (?,?,?,?,?,?,?)
        ");

        if (!$stmt) {
            throw new RuntimeException('Certification history prepare failed: ' . $con->error);
        }

        $certificationId = isset($old['certification_id']) ? (int)$old['certification_id'] : null;
        $oldJson = $oldPayload ? json_encode($oldPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
        $newJson = json_encode($newPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $action = 'STATE_STATUS_UPDATE';
        $userId = SessionManager::userId();
        $stmt->bind_param('iissssi', $certificationId, $facId, $nin, $oldJson, $newJson, $action, $userId);

        if (!$stmt->execute()) {
            throw new RuntimeException('Certification status update failed: ' . $stmt->error);
        }

        Event::dispatch('state.certification.status_updated', [
            'fac_id' => $facId,
            'fac_nin' => $nin,
            'status' => $status,
            'user_id' => $userId
        ]);

        return [
            'fac_id' => $facId,
            'fac_nin' => $nin,
            'status' => $status,
            'history_id' => $con->insert_id
        ];
    }

    /**
     * Handles assessment progress processing for this API workflow.
     */
    public static function assessmentProgress(mysqli $con, array $filters = [], bool $summaryOnly = false): array
    {
        if (!self::tableExists($con, 'assessment_master')) {
            return $summaryOnly ? ['total' => 0, 'active' => 0, 'completed' => 0, 'cancelled' => 0, 'facilities_with_assessment' => 0, 'active_facilities' => 0, 'completed_facilities' => 0, 'cancelled_facilities' => 0, 'facilities_without_assessment' => 0] : ['rows' => []];
        }

        $where = self::assessmentWhere($con, $filters);
        $useFacilityCache = self::tableExists($con, 'dashboard_facility_assessment_cache');
        $cacheWhere = $useFacilityCache ? self::dashboardFacilityCacheWhere($filters) : null;
        $statusRows = $useFacilityCache
            ? self::rows($con, "
                SELECT 'ACTIVE' AS status, COALESCE(SUM(c.assessment_active), 0) AS count
                FROM dashboard_facility_assessment_cache c
                {$cacheWhere['sql']}
                UNION ALL
                SELECT 'COMPLETED' AS status, COALESCE(SUM(c.assessment_completed), 0) AS count
                FROM dashboard_facility_assessment_cache c
                {$cacheWhere['sql']}
                UNION ALL
                SELECT 'CANCELLED' AS status, COALESCE(SUM(c.assessment_cancelled), 0) AS count
                FROM dashboard_facility_assessment_cache c
                {$cacheWhere['sql']}
                UNION ALL
                SELECT 'OTHER' AS status, COALESCE(SUM(c.assessment_other), 0) AS count
                FROM dashboard_facility_assessment_cache c
                {$cacheWhere['sql']}
            ", $cacheWhere['types'] . $cacheWhere['types'] . $cacheWhere['types'] . $cacheWhere['types'], array_merge($cacheWhere['params'], $cacheWhere['params'], $cacheWhere['params'], $cacheWhere['params']))
            : self::rows($con, "
                SELECT UPPER(COALESCE(a.status, 'UNKNOWN')) AS status, COUNT(*) AS count
                FROM assessment_master a
                {$where['sql']}
                GROUP BY UPPER(COALESCE(a.status, 'UNKNOWN'))
            ", $where['types'], $where['params']);

        $summary = ['total' => 0, 'active' => 0, 'completed' => 0, 'cancelled' => 0, 'other' => 0];
        foreach ($statusRows as $row) {
            $status = strtolower((string)($row['status'] ?? 'other'));
            $count = (int)($row['count'] ?? 0);
            $summary['total'] += $count;
            if (array_key_exists($status, $summary)) {
                $summary[$status] += $count;
            } else {
                $summary['other'] += $count;
            }
        }
        $facilityStatus = $useFacilityCache
            ? self::one($con, "
                SELECT
                    COUNT(DISTINCT c.fac_id) AS facilities_with_assessment,
                    COALESCE(SUM(CASE WHEN c.assessment_active > 0 THEN 1 ELSE 0 END), 0) AS active_facilities,
                    COALESCE(SUM(CASE WHEN c.assessment_completed > 0 THEN 1 ELSE 0 END), 0) AS completed_facilities,
                    COALESCE(SUM(CASE WHEN c.assessment_cancelled > 0 THEN 1 ELSE 0 END), 0) AS cancelled_facilities
                FROM dashboard_facility_assessment_cache c
                {$cacheWhere['sql']}
            ", $cacheWhere['types'], $cacheWhere['params'])
            : self::one($con, "
                SELECT
                    COUNT(DISTINCT a.fac_id_fk) AS facilities_with_assessment,
                    COUNT(DISTINCT CASE WHEN UPPER(COALESCE(a.status, '')) = 'ACTIVE' THEN a.fac_id_fk END) AS active_facilities,
                    COUNT(DISTINCT CASE WHEN UPPER(COALESCE(a.status, '')) = 'COMPLETED' THEN a.fac_id_fk END) AS completed_facilities,
                    COUNT(DISTINCT CASE WHEN UPPER(COALESCE(a.status, '')) = 'CANCELLED' THEN a.fac_id_fk END) AS cancelled_facilities
                FROM assessment_master a
                {$where['sql']}
            ", $where['types'], $where['params']);
        $summary['facilities_with_assessment'] = (int)($facilityStatus['facilities_with_assessment'] ?? 0);
        $summary['active_facilities'] = (int)($facilityStatus['active_facilities'] ?? 0);
        $summary['completed_facilities'] = (int)($facilityStatus['completed_facilities'] ?? 0);
        $summary['cancelled_facilities'] = (int)($facilityStatus['cancelled_facilities'] ?? 0);
        $summary['facilities_without_assessment'] = self::facilitiesWithoutAssessment($con, $filters, $useFacilityCache);
        // The registered total must come from the facility master. Assessment
        // history can contain orphaned/migrated facility IDs and must not
        // inflate the denominator shown to users.
        $summary['registered_facilities'] = (int)(self::facilityCategory($con, $filters)['total_facilities'] ?? 0);
        $summary['facilities_with_assessment'] = max(0, $summary['registered_facilities'] - $summary['facilities_without_assessment']);

        if ($summaryOnly) {
            return $summary;
        }

        $pagination = self::pagination($filters);
        $groupFacilities = (string)($filters['group_by_facility'] ?? '') === '1';
        $page = $pagination['page'];
        $perPage = $pagination['per_page'];
        $offset = $pagination['offset'];
        $detailTotal = self::one($con, "
            SELECT " . ($groupFacilities ? 'COUNT(DISTINCT a.fac_id_fk)' : 'COUNT(*)') . " AS row_count
            FROM assessment_master a
            {$where['sql']}
        ", $where['types'], $where['params']);

        $selectedDivision = trim((string)($filters['division'] ?? ''));
        $selectedDistrict = trim((string)($filters['district'] ?? ''));
        $divisionOptions = [];
        $districtOptions = [];
        $blockOptions = [];
        $facilityTypeOptions = [];
        foreach (self::facilitiesFromJson() as $filterFacility) {
            $divisionName = trim((string)($filterFacility['division'] ?? ''));
            $districtName = trim((string)($filterFacility['Dist_Name'] ?? $filterFacility['district'] ?? ''));
            $blockName = trim((string)($filterFacility['Block_Name'] ?? $filterFacility['block'] ?? ''));
            if ($divisionName !== '') $divisionOptions[$divisionName] = $divisionName;
            if ($districtName !== '' && ($selectedDivision === '' || strcasecmp($divisionName, $selectedDivision) === 0)) $districtOptions[$districtName] = $districtName;
            if ($blockName !== '' && ($selectedDistrict === '' || strcasecmp($districtName, $selectedDistrict) === 0)) $blockOptions[$blockName] = $blockName;
            $typeId = (string)($filterFacility['fac_type_id'] ?? $filterFacility['Health_facilty_type'] ?? '');
            $typeName = self::facilityTypeLabel($filterFacility);
            if ($typeId !== '' && $typeName !== '') $facilityTypeOptions[$typeId] = $typeName;
        }
        natcasesort($divisionOptions);
        natcasesort($districtOptions);
        natcasesort($blockOptions);
        natcasesort($facilityTypeOptions);

        // Jharkhand is organised directly by district and block; never fall
        // back to a Division-level assessment view when no filter is chosen.
        $viewBy = $selectedDistrict !== '' ? 'BLOCK' : 'DISTRICT';
        $requestedView = strtoupper(trim((string)($filters['view_by'] ?? '')));
        if (in_array($requestedView, ['DISTRICT', 'BLOCK'], true)) $viewBy = $requestedView;
        $assessmentLocations = $useFacilityCache
            ? self::rows($con, "
                SELECT c.fac_id AS fac_id_fk, UPPER(COALESCE(c.assessment_status, 'UNKNOWN')) AS status,
                       c.assessment_total, c.assessment_active, c.assessment_completed, c.assessment_cancelled, c.assessment_other
                FROM dashboard_facility_assessment_cache c
                {$cacheWhere['sql']} AND c.assessment_total > 0
            ", $cacheWhere['types'], $cacheWhere['params'])
            : self::rows($con, "
                SELECT a.fac_id_fk, UPPER(COALESCE(a.status, 'UNKNOWN')) AS status
                FROM assessment_master a
                {$where['sql']}
            ", $where['types'], $where['params']);
        $allFacilitiesById = self::facilitiesById();
        $distributions = ['DIVISION' => [], 'DISTRICT' => [], 'BLOCK' => []];
        foreach ($assessmentLocations as $assessmentLocation) {
            $facility = $allFacilitiesById[(int)($assessmentLocation['fac_id_fk'] ?? 0)] ?? [];
            $status = strtolower((string)($assessmentLocation['status'] ?? ''));
            $facilityId = (int)($assessmentLocation['fac_id_fk'] ?? 0);
            $assessmentCounts = $useFacilityCache
                ? [
                    'total' => (int)($assessmentLocation['assessment_total'] ?? 0),
                    'active' => (int)($assessmentLocation['assessment_active'] ?? 0),
                    'completed' => (int)($assessmentLocation['assessment_completed'] ?? 0),
                    'cancelled' => (int)($assessmentLocation['assessment_cancelled'] ?? 0)
                ]
                : ['total' => 1, 'active' => $status === 'active' ? 1 : 0, 'completed' => $status === 'completed' ? 1 : 0, 'cancelled' => $status === 'cancelled' ? 1 : 0];
            foreach (['DIVISION' => 'division', 'DISTRICT' => 'Dist_Name', 'BLOCK' => 'Block_Name'] as $level => $column) {
                $label = trim((string)($facility[$column] ?? ''));
                if ($label === '') $label = 'Unassigned ' . strtolower($level);
                if (!isset($distributions[$level][$label])) $distributions[$level][$label] = ['label' => $label, 'total' => 0, 'active' => 0, 'completed' => 0, 'cancelled' => 0, '_facilities' => [], '_facility_statuses' => [], '_facility_types' => []];
                $distributions[$level][$label]['total'] += $assessmentCounts['total'];
                foreach (['active', 'completed', 'cancelled'] as $countStatus) $distributions[$level][$label][$countStatus] += $assessmentCounts[$countStatus];
                if ($facilityId > 0) {
                    $distributions[$level][$label]['_facilities'][$facilityId] = true;
                    $facilityType = self::facilityTypeLabel($facility) ?: 'Unknown';
                    $distributions[$level][$label]['_facility_types'][$facilityType][$facilityId] = true;
                    if (in_array($status, ['active', 'completed', 'cancelled'], true)) $distributions[$level][$label]['_facility_statuses'][$status][$facilityId] = true;
                }
            }
        }
        $formatDistribution = static function (array $distribution): array {
            $rows = array_values($distribution);
            foreach ($rows as &$row) {
                $row['completion_percentage'] = self::percent((float)$row['completed'], (float)$row['total']);
                $row['facility_count'] = count($row['_facilities']);
                $row['facility_type_breakdown'] = [];
                foreach (($row['_facility_types'] ?? []) as $type => $facilityIds) $row['facility_type_breakdown'][] = ['type' => $type, 'count' => count($facilityIds)];
                usort($row['facility_type_breakdown'], static fn(array $a, array $b): int => ($b['count'] <=> $a['count']) ?: strcasecmp($a['type'], $b['type']));
                foreach (['active', 'completed', 'cancelled'] as $status) $row[$status . '_facilities'] = count($row['_facility_statuses'][$status] ?? []);
                unset($row['_facilities'], $row['_facility_statuses'], $row['_facility_types']);
            }
            unset($row);
            usort($rows, static fn(array $a, array $b): int => ($b['completion_percentage'] <=> $a['completion_percentage']) ?: strcasecmp((string)$a['label'], (string)$b['label']));
            return $rows;
        };
        $divisionDistribution = $formatDistribution($distributions['DIVISION']);
        $districtDistribution = $formatDistribution($distributions['DISTRICT']);
        $blockDistribution = $formatDistribution($distributions['BLOCK']);
        $distributionRows = match ($viewBy) { 'BLOCK' => $blockDistribution, 'DISTRICT' => $districtDistribution, default => $divisionDistribution };

        $facilityPageIds = [];
        if ($groupFacilities) {
            $facilityPage = self::rows($con, "
                SELECT a.fac_id_fk, MAX(a.assessment_id) AS latest_id
                FROM assessment_master a {$where['sql']}
                GROUP BY a.fac_id_fk ORDER BY latest_id DESC, a.fac_id_fk DESC
                LIMIT ? OFFSET ?
            ", $where['types'] . 'ii', array_merge($where['params'], [$perPage, $offset]));
            $facilityPageIds = array_map(static fn($item) => (int)$item['fac_id_fk'], $facilityPage);
        }
        $pageFilter = $groupFacilities
            ? ($facilityPageIds ? ' AND a.fac_id_fk IN (' . implode(',', array_fill(0, count($facilityPageIds), '?')) . ')' : ' AND 1=0')
            : '';
        $pageLimit = $groupFacilities ? '' : ' LIMIT ? OFFSET ?';
        $pageTypes = $groupFacilities ? str_repeat('i', count($facilityPageIds)) : 'ii';
        $pageParams = $groupFacilities ? $facilityPageIds : [$perPage, $offset];
        $rows = self::rows($con, "
            SELECT
                a.fac_id_fk,
                a.assessment_id,
                a.assessment_name,
                a.framework_code,
                a.round_id,
                fr.round_no,
                a.start_date,
                a.end_date,
                a.completed_on,
                a.cancelled_on,
                a.status
            FROM assessment_master a
            LEFT JOIN facility_assessment_round fr ON fr.round_id = a.round_id
            {$where['sql']} {$pageFilter}
            ORDER BY a.assessment_id DESC
            {$pageLimit}
        ", $where['types'] . $pageTypes, array_merge($where['params'], $pageParams));

        $facilitiesById = self::facilitiesById();
        $assessmentIds = [];
        $facilityLatest = [];

        foreach ($rows as &$row) {
            $assessmentId = (int)($row['assessment_id'] ?? 0);
            $facId = (int)($row['fac_id_fk'] ?? 0);
            if ($assessmentId > 0) {
                $assessmentIds[] = $assessmentId;
            }
            if ($facId > 0 && !isset($facilityLatest[$facId])) {
                $facilityLatest[$facId] = $assessmentId;
            }

            $facility = $facilitiesById[(int)($row['fac_id_fk'] ?? 0)] ?? [];
            $row['division'] = $facility['division'] ?? '';
            $row['state_name'] = $facility['state_name'] ?? '';
            $row['district'] = $facility['Dist_Name'] ?? '';
            $row['block'] = $facility['Block_Name'] ?? '';
            $row['fac_name'] = $facility['fac_name'] ?? '';
            $row['NIN_no'] = $facility['NIN_no'] ?? $facility['nin_no'] ?? '';
        }
        unset($row);

        $assessmentIds = array_values(array_unique(array_filter($assessmentIds)));
        $deptMap = self::assessmentDepartmentProgress($con, $assessmentIds);
        $responseMap = self::assessmentResponseProgress($con, $assessmentIds);
        $actionPlanMap = self::assessmentActionPlanProgress($con, $assessmentIds);
        // Area-of-concern scorecards parse framework data and aggregate every
        // completed checkpoint. They are optional detail data, so do not make
        // the main Assessment Progress page wait for them on every refresh.
        $includeModels = (string)($filters['include_models'] ?? '') === '1';
        $engineCache = [];
        $healthAssessmentScores = [];
        $healthRoundScores = [];

        if ($includeModels && !self::isEducationDomain()) {
            $frameworkByAssessment = [];
            $roundMembers = [];
            $roundIds = [];
            foreach ($rows as $progressRow) {
                if (strtoupper((string)($progressRow['status'] ?? '')) !== 'COMPLETED') continue;
                $assessmentId = (int)($progressRow['assessment_id'] ?? 0);
                if ($assessmentId > 0) $frameworkByAssessment[$assessmentId] = (string)($progressRow['framework_code'] ?: 'saqshi-nqas');
                $roundId = (int)($progressRow['round_id'] ?? 0);
                if ($roundId > 0) $roundIds[$roundId] = true;
            }
            if ($roundIds) {
                $roundList = array_keys($roundIds);
                $placeholders = implode(',', array_fill(0, count($roundList), '?'));
                $roundRows = self::rows($con, "SELECT assessment_id, round_id, framework_code FROM assessment_master WHERE round_id IN ({$placeholders}) AND UPPER(status) = 'COMPLETED'", str_repeat('i', count($roundList)), $roundList);
                foreach ($roundRows as $roundRow) {
                    $assessmentId = (int)$roundRow['assessment_id'];
                    $roundId = (int)$roundRow['round_id'];
                    $frameworkByAssessment[$assessmentId] = (string)($roundRow['framework_code'] ?: 'saqshi-nqas');
                    $roundMembers[$roundId][] = $assessmentId;
                }
            }
            $healthAssessmentScores = self::healthcareAreaScoresByAssessment($con, $frameworkByAssessment);
            foreach ($roundMembers as $roundId => $memberIds) {
                $healthRoundScores[$roundId] = self::combineHealthcareAreaScores(array_intersect_key($healthAssessmentScores, array_flip($memberIds)));
            }
        }

        foreach ($rows as &$row) {
            $assessmentId = (int)($row['assessment_id'] ?? 0);
            $facId = (int)($row['fac_id_fk'] ?? 0);
            $facility = $facilitiesById[$facId] ?? [];
            $facTypeId = (int)($facility['fac_type_id'] ?? $facility['Health_facilty_type'] ?? 0);
            $deptProgress = $deptMap[$assessmentId] ?? [
                'dept_ids' => [],
                'total_departments' => 0,
                'completed_departments' => 0
            ];
            $responseProgress = $responseMap[$assessmentId] ?? [
                'checkpoint_done' => 0,
                'obtained_score' => 0,
                'final_obtained_score' => 0,
                'total_score' => 0,
                'revised_checkpoints' => 0
            ];
            $actionProgress = $actionPlanMap[$assessmentId] ?? [
                'total_action_plans' => 0,
                'completed_action_plans' => 0
            ];
            $checkpointDone = (int)$responseProgress['checkpoint_done'];
            $scoreBase = (self::isEducationDomain() || $groupFacilities) ? self::assessmentScoreBase(
                (string)($row['framework_code'] ?: 'saqshi-nqas'),
                $facTypeId,
                $deptProgress['dept_ids'],
                $engineCache
            ) : ['total_checkpoints' => $groupFacilities ? (int)($deptProgress['total_checkpoints'] ?? 0) : $checkpointDone, 'total_score' => (float)($responseProgress['total_score'] ?? 0)];
            $totalCheckpoints = (int)$scoreBase['total_checkpoints'];
            $totalScore = (float)$scoreBase['total_score'];
            $originalObtained = (float)$responseProgress['obtained_score'];
            $finalObtained = (float)$responseProgress['final_obtained_score'];
            $totalActionPlans = (int)$actionProgress['total_action_plans'];
            $completedActionPlans = (int)$actionProgress['completed_action_plans'];

            $row['is_latest'] = $facId > 0 && ($facilityLatest[$facId] ?? 0) === $assessmentId;
            $row['total_departments'] = (int)$deptProgress['total_departments'];
            $row['completed_departments'] = (int)$deptProgress['completed_departments'];
            $row['pending_departments'] = max(0, (int)$deptProgress['total_departments'] - (int)$deptProgress['completed_departments']);
            $row['checkpoint_done'] = $checkpointDone;
            $row['response_zero'] = (int)($responseProgress['response_zero'] ?? 0);
            $row['response_one'] = (int)($responseProgress['response_one'] ?? 0);
            $row['response_two'] = (int)($responseProgress['response_two'] ?? 0);
            $row['checkpoint_left'] = max(0, $totalCheckpoints - $checkpointDone);
            $row['total_checkpoints'] = $totalCheckpoints;
            $row['total_action_plans'] = $totalActionPlans;
            $row['completed_action_plans'] = $completedActionPlans;
            $row['pending_action_plans'] = max(0, $totalActionPlans - $completedActionPlans);
            $row['obtained_score'] = round($originalObtained, 2);
            $row['final_obtained_score'] = round($finalObtained, 2);
            $row['total_score'] = round($totalScore, 2);
            $row['score_percent'] = $totalScore > 0 ? round((($groupFacilities ? $originalObtained : $finalObtained) / $totalScore) * 100, 2) : 0;
            $row['baseline_score_percent'] = $totalScore > 0 ? round(($originalObtained / $totalScore) * 100, 2) : 0;
            $row['revised_checkpoints'] = (int)$responseProgress['revised_checkpoints'];
            $completedUnitIds = array_values($deptProgress['completed_dept_ids'] ?? $deptProgress['dept_ids']);
            $frameworkCode = (string)($row['framework_code'] ?: 'saqshi-nqas');
            if ($includeModels && strtoupper((string)($row['status'] ?? '')) === 'COMPLETED') {
                $row['model_score'] = self::isEducationDomain()
                    ? self::assessmentModelCategory($con, $assessmentId, $frameworkCode, $facTypeId, $completedUnitIds)
                    : ($healthAssessmentScores[$assessmentId] ?? null);
            } else {
                $row['model_score'] = null;
            }
            $row['round_score'] = $includeModels && self::isEducationDomain()
                ? self::roundModelCategory($con, (int)($row['round_id'] ?? 0), $frameworkCode, $facTypeId)
                : ($includeModels ? ($healthRoundScores[(int)($row['round_id'] ?? 0)] ?? null) : null);

            // One assessor record represents one claimed Class/Department.
            // Display the configured label, never the old numeric fallback.
            $unitIds = array_values($deptProgress['dept_ids'] ?? []);
            if ($unitIds && !$groupFacilities) {
                $unitName = self::assessmentUnitName(
                    (string)($row['framework_code'] ?? ''),
                    $facTypeId,
                    (int)$unitIds[0]
                );
                if ($unitName !== '') {
                    $prefix = str_starts_with((string)($row['assessment_name'] ?? ''), 'Reassessment') ? 'Reassessment' : 'New Assessment';
                    $date = trim((string)($row['start_date'] ?? ''));
                    $row['assessment_name'] = $prefix . ' - ' . $unitName . ($date !== '' ? ' - ' . date('d M Y', strtotime($date)) : '');
                }
            }
        }
        unset($row);

        return [
            'summary' => $summary,
            'distribution' => $distributionRows,
            'division_distribution' => $divisionDistribution,
            'district_distribution' => $districtDistribution,
            'view_by' => $viewBy,
            'filter_options' => [
                'divisions' => array_values($divisionOptions),
                'districts' => array_values($districtOptions),
                'blocks' => array_values($blockOptions),
                'facility_types' => $facilityTypeOptions
            ],
            'pagination' => self::paginationMeta($pagination, (int)($detailTotal['row_count'] ?? 0)),
            'rows' => $rows
        ];
    }

    /** Counts each facility once using its newest completed assessment score. */
    public static function latestCompletedScoreBands(mysqli $con, array $filters = []): array
    {
        $empty = ['scored_facilities' => 0, 'below_60' => 0, 'from_60_to_below_80' => 0, 'at_or_above_80' => 0];
        if (!self::tableExists($con, 'assessment_master') || !self::tableExists($con, 'facilities')) return $empty;

        $responseTable = self::tableExists($con, 'assessment_response')
            ? 'assessment_response'
            : (self::tableExists($con, 'assessment_cycle_response') ? 'assessment_cycle_response' : '');
        if ($responseTable === '') return $empty;

        $assessmentColumn = self::columnExists($con, $responseTable, 'assessment_id') ? 'assessment_id' : 'cycle_id';
        $actionJoin = '';
        $scoreExpression = 'r.score';
        if (self::tableExists($con, 'assessment_action_plan')) {
            $actionJoin = "
                LEFT JOIN assessment_action_plan ap
                  ON ap.assessment_id = r.{$assessmentColumn}
                 AND ap.dept_id = r.dept_id
                 AND ap.checkpoint_id = r.checkpoint_id
            ";
            $scoreExpression = 'COALESCE(ap.revised_score, r.score)';
        }

        $where = self::facilityWhere($con, $filters);
        $row = self::one($con, "
            SELECT
                COUNT(*) AS scored_facilities,
                SUM(CASE WHEN scores.score_percent < 60 THEN 1 ELSE 0 END) AS below_60,
                SUM(CASE WHEN scores.score_percent >= 60 AND scores.score_percent < 80 THEN 1 ELSE 0 END) AS from_60_to_below_80,
                SUM(CASE WHEN scores.score_percent >= 80 THEN 1 ELSE 0 END) AS at_or_above_80
            FROM (
                SELECT a.fac_id_fk,
                       ROUND(COALESCE(SUM({$scoreExpression}), 0) * 100 / (COUNT(DISTINCT r.checkpoint_id) * 2), 2) AS score_percent
                FROM assessment_master a
                INNER JOIN (
                    SELECT fac_id_fk, MAX(assessment_id) AS assessment_id
                    FROM assessment_master
                    WHERE UPPER(COALESCE(status, '')) = 'COMPLETED'
                    GROUP BY fac_id_fk
                ) latest ON latest.assessment_id = a.assessment_id
                INNER JOIN {$responseTable} r ON r.{$assessmentColumn} = a.assessment_id
                {$actionJoin}
                LEFT JOIN facilities f ON f.fac_id = a.fac_id_fk
                {$where['sql']} AND UPPER(COALESCE(a.status, '')) = 'COMPLETED'
                GROUP BY a.fac_id_fk
                HAVING COUNT(DISTINCT r.checkpoint_id) > 0
            ) scores
        ", $where['types'], $where['params']);

        return [
            'scored_facilities' => (int)($row['scored_facilities'] ?? 0),
            'below_60' => (int)($row['below_60'] ?? 0),
            'from_60_to_below_80' => (int)($row['from_60_to_below_80'] ?? 0),
            'at_or_above_80' => (int)($row['at_or_above_80'] ?? 0)
        ];
    }

    /**
     * Handles assessment department progress processing for this API workflow.
     */
    private static function assessmentUnitName(string $frameworkCode, int $facilityTypeId, int $deptId): string
    {
        if ($deptId <= 0) return '';
        static $unitNames = [];
        static $frameworks = [];
        $cacheKey = $frameworkCode . ':' . $facilityTypeId . ':' . $deptId;
        if (array_key_exists($cacheKey, $unitNames)) return $unitNames[$cacheKey];
        $domainPath = __DIR__ . '/../config/domain.json';
        $domain = is_file($domainPath) ? (json_decode((string)file_get_contents($domainPath), true) ?: []) : [];
        if (($domain['profile_code'] ?? $domain['domain'] ?? '') === 'education') {
            $masterPath = __DIR__ . '/../config/masters/department.json';
            $master = is_file($masterPath) ? (json_decode((string)file_get_contents($masterPath), true) ?: []) : [];
            foreach (($master['education']['facility_types'][(string)$facilityTypeId] ?? []) as $unit) {
                if ((int)($unit['dept_id'] ?? 0) === $deptId) return $unitNames[$cacheKey] = (string)($unit['dept_name'] ?? '');
            }
        }
        try {
            if (!isset($frameworks[$frameworkCode])) $frameworks[$frameworkCode] = FrameworkEngine::load($frameworkCode);
            foreach ($frameworks[$frameworkCode]->getDepartments($facilityTypeId) as $unit) {
                if ((int)($unit['dept_id'] ?? $unit['fac_dept_id'] ?? 0) === $deptId) return $unitNames[$cacheKey] = (string)($unit['dept_name'] ?? '');
            }
        } catch (Throwable $e) { }
        return $unitNames[$cacheKey] = '';
    }

    private static function assessmentDepartmentProgress(mysqli $con, array $assessmentIds): array
    {
        if (!$assessmentIds) {
            return [];
        }

        $map = [];
        $placeholders = implode(',', array_fill(0, count($assessmentIds), '?'));
        $types = str_repeat('i', count($assessmentIds));

        if (self::tableExists($con, 'assessment_department_status')) {
            $departmentStatusColumn = self::departmentStatusAssessmentColumn($con);

            $rows = self::rows($con, "
                SELECT {$departmentStatusColumn} AS assessment_id, dept_id
                FROM assessment_department_status
                WHERE is_active = 1
                  AND {$departmentStatusColumn} IN ({$placeholders})
            ", $types, $assessmentIds);

            foreach ($rows as $row) {
                $assessmentId = (int)($row['assessment_id'] ?? 0);
                $deptId = (int)($row['dept_id'] ?? 0);
                if ($assessmentId <= 0 || $deptId <= 0) {
                    continue;
                }
                $map[$assessmentId]['dept_ids'][$deptId] = $deptId;
            }
        }

        if (self::tableExists($con, 'assessment_department')) {
            $checkpointTotalColumn = self::columnExists($con, 'assessment_department', 'total_checkpoints') ? 'total_checkpoints' : '0';
            $rows = self::rows($con, "
                SELECT assessment_id, dept_id, {$checkpointTotalColumn} AS total_checkpoints, UPPER(COALESCE(status, '')) AS status
                FROM assessment_department
                WHERE assessment_id IN ({$placeholders})
            ", $types, $assessmentIds);

            foreach ($rows as $row) {
                $assessmentId = (int)($row['assessment_id'] ?? 0);
                $deptId = (int)($row['dept_id'] ?? 0);
                if ($assessmentId <= 0 || $deptId <= 0) {
                    continue;
                }
                $map[$assessmentId]['dept_ids'][$deptId] = $deptId;
                $map[$assessmentId]['total_checkpoints'] = ($map[$assessmentId]['total_checkpoints'] ?? 0) + (int)($row['total_checkpoints'] ?? 0);
                if (($row['status'] ?? '') === 'COMPLETED') {
                    $map[$assessmentId]['completed_dept_ids'][$deptId] = $deptId;
                }
            }
        }

        foreach ($map as $assessmentId => $details) {
            $map[$assessmentId]['dept_ids'] = array_values($details['dept_ids'] ?? []);
            $map[$assessmentId]['total_departments'] = count($map[$assessmentId]['dept_ids']);
            $map[$assessmentId]['completed_departments'] = count($details['completed_dept_ids'] ?? []);
        }

        return $map;
    }

    /**
     * Handles assessment response progress processing for this API workflow.
     */
    private static function assessmentResponseProgress(mysqli $con, array $assessmentIds): array
    {
        if (!$assessmentIds) {
            return [];
        }

        $responseTable = self::tableExists($con, 'assessment_response')
            ? 'assessment_response'
            : (self::tableExists($con, 'assessment_cycle_response') ? 'assessment_cycle_response' : '');

        if ($responseTable === '') {
            return [];
        }

        $assessmentColumn = self::columnExists($con, $responseTable, 'assessment_id') ? 'assessment_id' : 'cycle_id';
        if (!self::columnExists($con, $responseTable, $assessmentColumn)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($assessmentIds), '?'));
        $types = str_repeat('i', count($assessmentIds));
        $actionJoin = '';
        $finalScore = 'r.score';
        $revisedFlag = '0';
        $responseValue = self::columnExists($con, $responseTable, 'response_value') ? 'r.response_value' : "''";

        if (self::tableExists($con, 'assessment_action_plan')) {
            $actionJoin = "
                LEFT JOIN assessment_action_plan ap
                  ON ap.assessment_id = r.{$assessmentColumn}
                 AND ap.dept_id = r.dept_id
                 AND ap.checkpoint_id = r.checkpoint_id
            ";
            $finalScore = 'COALESCE(ap.revised_score, r.score)';
            $revisedFlag = 'CASE WHEN ap.revised_score IS NOT NULL THEN 1 ELSE 0 END';
        }

        $rows = self::rows($con, "
            SELECT
                r.{$assessmentColumn} AS assessment_id,
                COUNT(DISTINCT r.checkpoint_id) AS checkpoint_done,
                SUM(CASE WHEN {$responseValue} = '0' THEN 1 ELSE 0 END) AS response_zero,
                SUM(CASE WHEN {$responseValue} = '1' THEN 1 ELSE 0 END) AS response_one,
                SUM(CASE WHEN {$responseValue} = '2' THEN 1 ELSE 0 END) AS response_two,
                ROUND(COALESCE(SUM(r.score), 0), 2) AS obtained_score,
                ROUND(COALESCE(SUM({$finalScore}), 0), 2) AS final_obtained_score,
                ROUND(COALESCE(SUM(r.max_score), 0), 2) AS total_score,
                SUM({$revisedFlag}) AS revised_checkpoints
            FROM {$responseTable} r
            {$actionJoin}
            WHERE r.{$assessmentColumn} IN ({$placeholders})
            GROUP BY r.{$assessmentColumn}
        ", $types, $assessmentIds);

        $map = [];
        foreach ($rows as $row) {
            $map[(int)$row['assessment_id']] = [
                'checkpoint_done' => (int)($row['checkpoint_done'] ?? 0),
                'response_zero' => (int)($row['response_zero'] ?? 0),
                'response_one' => (int)($row['response_one'] ?? 0),
                'response_two' => (int)($row['response_two'] ?? 0),
                'obtained_score' => (float)($row['obtained_score'] ?? 0),
                'final_obtained_score' => (float)($row['final_obtained_score'] ?? 0),
                'total_score' => (float)($row['total_score'] ?? 0),
                'revised_checkpoints' => (int)($row['revised_checkpoints'] ?? 0)
            ];
        }

        return $map;
    }

    /**
     * Handles assessment action plan progress processing for this API workflow.
     */
    private static function assessmentActionPlanProgress(mysqli $con, array $assessmentIds): array
    {
        if (!$assessmentIds || !self::tableExists($con, 'assessment_action_plan')) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($assessmentIds), '?'));
        $types = str_repeat('i', count($assessmentIds));
        $rows = self::rows($con, "
            SELECT
                assessment_id,
                COUNT(*) AS total_action_plans,
                SUM(CASE WHEN UPPER(COALESCE(status, '')) IN ('COMPLETED','CLOSED') THEN 1 ELSE 0 END) AS completed_action_plans
            FROM assessment_action_plan
            WHERE assessment_id IN ({$placeholders})
            GROUP BY assessment_id
        ", $types, $assessmentIds);

        $map = [];
        foreach ($rows as $row) {
            $map[(int)$row['assessment_id']] = [
                'total_action_plans' => (int)($row['total_action_plans'] ?? 0),
                'completed_action_plans' => (int)($row['completed_action_plans'] ?? 0)
            ];
        }

        return $map;
    }

    /**
     * Handles assessment score base processing for this API workflow.
     */
    private static function assessmentScoreBase(string $frameworkCode, int $facTypeId, array $deptIds, array &$engineCache): array
    {
        if ($facTypeId <= 0 || !$deptIds) {
            return ['total_checkpoints' => 0, 'total_score' => 0];
        }

        static $scoreBaseCache = [];
        $departmentIds = array_values(array_unique(array_filter(array_map('intval', $deptIds), static fn($id) => $id > 0)));
        sort($departmentIds);
        $cacheKey = $frameworkCode . ':' . $facTypeId . ':' . implode(',', $departmentIds);
        if (isset($scoreBaseCache[$cacheKey])) {
            return $scoreBaseCache[$cacheKey];
        }

        try {
            if (!isset($engineCache[$frameworkCode])) {
                $engineCache[$frameworkCode] = FrameworkEngine::load($frameworkCode);
            }

            $totalCheckpoints = 0;
            $totalScore = 0.0;

            foreach ($departmentIds as $deptId) {
                if ($deptId <= 0) {
                    continue;
                }

                $seen = [];
                foreach ($engineCache[$frameworkCode]->getCheckpoints($facTypeId, $deptId) as $checkpoint) {
                    $checkpointId = (string)($checkpoint['csqa_id'] ?? '');
                    if ($checkpointId === '' || isset($seen[$checkpointId])) {
                        continue;
                    }

                    $seen[$checkpointId] = true;
                    $totalCheckpoints++;
                    $totalScore += self::checkpointMaxScore($checkpoint);
                }
            }

            return $scoreBaseCache[$cacheKey] = ['total_checkpoints' => $totalCheckpoints, 'total_score' => $totalScore];
        } catch (Throwable $e) {
            if (class_exists('ErrorHandler')) {
                ErrorHandler::log('State assessment score base failed', [
                    'framework' => $frameworkCode,
                    'facility_type' => $facTypeId,
                    'error' => $e->getMessage()
                ]);
            }

            return ['total_checkpoints' => 0, 'total_score' => 0];
        }
    }

    /**
     * Handles checkpoint max score processing for this API workflow.
     */
    private static function checkpointMaxScore(array $checkpoint): float
    {
        $options = $checkpoint['response']['options'] ?? [];
        if (!is_array($options) || !$options) {
            return 2.0;
        }

        $scores = array_map(fn($option) => (float)($option['score'] ?? 0), $options);
        $max = max($scores);

        return $max > 0 ? $max : 2.0;
    }

    /** Config-driven Education class category, exposed to State monitoring. */
    private static function assessmentModelCategory(mysqli $con, int $assessmentId, string $frameworkCode, int $facTypeId, array $deptIds): ?array
    {
        $policyPath = __DIR__ . '/../config/scoring/' . basename($frameworkCode) . '.json';
        $policy = is_file($policyPath) ? json_decode((string)file_get_contents($policyPath), true) : [];
        $configuredDomains = $policy['domains'] ?? $policy['areas_of_concern'] ?? $policy['models'] ?? [];
        if (!is_array($policy) || empty($configuredDomains) || !$deptIds) return null;
        $categoryFor = static function (float $percentage) use ($policy): ?array {
            foreach (($policy['performance_levels'] ?? []) as $level) {
                $min = isset($level['min_percent']) ? (float)$level['min_percent'] : null;
                $max = isset($level['max_percent']) ? (float)$level['max_percent'] : null;
                $minOk = $min === null || (($level['min_inclusive'] ?? true) ? $percentage >= $min : $percentage > $min);
                $maxOk = $max === null || (($level['max_inclusive'] ?? true) ? $percentage <= $max : $percentage < $max);
                if ($minOk && $maxOk) return ['name' => $level['name'] ?? '', 'points' => (int)($level['points'] ?? 0)];
            }
            return null;
        };
        try {
            $engine = FrameworkEngine::load($frameworkCode);
            if ($engine->getFacilityTypeById($facTypeId) === null && count($engine->getFacilityTypes()) === 1) {
                $facTypeId = (int)($engine->getFacilityTypes()[0]['fac_type_id'] ?? 0);
            }
            $configured = [];
            foreach ($configuredDomains as $model) {
                $name = preg_replace('/\s+/', ' ', trim((string)($model['domain_name'] ?? $model['area_of_concern_name'] ?? $model['model_name'] ?? '')));
                if ($name !== '') $configured[$name] = ['obtained' => 0.0, 'possible' => 0.0, 'total_checkpoints' => 0, 'answered_checkpoints' => 0];
            }
            $responses = self::rows($con, "SELECT checkpoint_id, score FROM assessment_response WHERE assessment_id = ?", 'i', [$assessmentId]);
            $responseMap = [];
            foreach ($responses as $response) $responseMap[(string)$response['checkpoint_id']] = (float)$response['score'];
            foreach (array_unique(array_map('intval', $deptIds)) as $deptId) {
                foreach ($engine->getCheckpoints($facTypeId, $deptId) as $checkpoint) {
                    $checkpointId = (string)($checkpoint['csqa_id'] ?? '');
                    $modelName = preg_replace('/\s+/', ' ', trim((string)($checkpoint['_concern_name'] ?? '')));
                    if ($checkpointId === '' || !isset($configured[$modelName])) continue;
                    $configured[$modelName]['total_checkpoints']++;
                    $configured[$modelName]['possible'] += self::checkpointMaxScore($checkpoint);
                    if (array_key_exists($checkpointId, $responseMap)) {
                        $configured[$modelName]['answered_checkpoints']++;
                        $configured[$modelName]['obtained'] += $responseMap[$checkpointId];
                    }
                }
            }
            $percentages = [];
            $models = [];
            $totalObtained = 0.0;
            $totalPossible = 0.0;
            foreach ($configured as $modelName => $model) {
                if ($model['possible'] <= 0) continue;
                $modelPercentage = round(($model['obtained'] / $model['possible']) * 100, 2);
                $percentages[] = $modelPercentage;
                $totalObtained += $model['obtained'];
                $totalPossible += $model['possible'];
                $models[] = ['model_name' => $modelName, 'percentage' => $modelPercentage, 'obtained_score' => $model['obtained'], 'total_score' => $model['possible'], 'answered_checkpoints' => $model['answered_checkpoints'], 'total_checkpoints' => $model['total_checkpoints'], 'category' => $categoryFor($modelPercentage)];
            }
            if (!$percentages) return null;
            $percentage = $totalPossible > 0 ? round(($totalObtained / $totalPossible) * 100, 2) : 0;
            return ['percentage' => $percentage, 'category' => $categoryFor($percentage), 'models' => $models];
        } catch (Throwable $e) { return null; }
    }

    /** Builds Area of Concern scorecards for many assessments in one response query. */
    private static function healthcareAreaScoresByAssessment(mysqli $con, array $frameworkByAssessment): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', array_keys($frameworkByAssessment)))));
        if (!$ids) return [];
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = self::rows($con, "SELECT assessment_id, checkpoint_id, COALESCE(SUM(score), 0) AS obtained_score, COALESCE(SUM(max_score), 0) AS total_score, COUNT(*) AS answered_checkpoints FROM assessment_response WHERE assessment_id IN ({$placeholders}) GROUP BY assessment_id, checkpoint_id", str_repeat('i', count($ids)), $ids);
        $areaMaps = [];
        $scores = [];
        foreach ($rows as $row) {
            $assessmentId = (int)$row['assessment_id'];
            $framework = (string)($frameworkByAssessment[$assessmentId] ?? 'saqshi-nqas');
            if (!isset($areaMaps[$framework])) $areaMaps[$framework] = self::frameworkCheckpointDomains($framework);
            $area = $areaMaps[$framework][(int)($row['checkpoint_id'] ?? 0)] ?? '';
            $total = (float)($row['total_score'] ?? 0);
            if ($area === '' || $total <= 0) continue;
            if (!isset($scores[$assessmentId])) $scores[$assessmentId] = ['obtained_score' => 0.0, 'total_score' => 0.0, '_models' => []];
            if (!isset($scores[$assessmentId]['_models'][$area])) $scores[$assessmentId]['_models'][$area] = ['model_name' => $area, 'obtained_score' => 0.0, 'total_score' => 0.0, 'answered_checkpoints' => 0, 'total_checkpoints' => 0, 'category' => null];
            $model = &$scores[$assessmentId]['_models'][$area];
            $model['obtained_score'] += (float)($row['obtained_score'] ?? 0);
            $model['total_score'] += $total;
            $model['answered_checkpoints'] += (int)($row['answered_checkpoints'] ?? 0);
            $model['total_checkpoints']++;
            unset($model);
            $scores[$assessmentId]['obtained_score'] += (float)($row['obtained_score'] ?? 0);
            $scores[$assessmentId]['total_score'] += $total;
        }
        foreach ($scores as &$score) {
            $score['percentage'] = round(($score['obtained_score'] / $score['total_score']) * 100, 2);
            foreach ($score['_models'] as &$model) $model['percentage'] = round(($model['obtained_score'] / $model['total_score']) * 100, 2);
            unset($model);
            $score['models'] = array_values($score['_models']);
            $score['category'] = null;
            unset($score['_models']);
        }
        unset($score);
        return $scores;
    }

    /** Combines completed assessment Area of Concern scorecards into a round scorecard. */
    private static function combineHealthcareAreaScores(array $scores): ?array
    {
        $combined = ['obtained_score' => 0.0, 'total_score' => 0.0, '_models' => []];
        foreach ($scores as $score) {
            $combined['obtained_score'] += (float)($score['obtained_score'] ?? 0);
            $combined['total_score'] += (float)($score['total_score'] ?? 0);
            foreach (($score['models'] ?? []) as $model) {
                $name = (string)($model['model_name'] ?? '');
                if ($name === '') continue;
                if (!isset($combined['_models'][$name])) $combined['_models'][$name] = ['model_name' => $name, 'obtained_score' => 0.0, 'total_score' => 0.0, 'answered_checkpoints' => 0, 'total_checkpoints' => 0, 'category' => null];
                $combined['_models'][$name]['obtained_score'] += (float)($model['obtained_score'] ?? 0);
                $combined['_models'][$name]['total_score'] += (float)($model['total_score'] ?? 0);
                $combined['_models'][$name]['answered_checkpoints'] += (int)($model['answered_checkpoints'] ?? 0);
                $combined['_models'][$name]['total_checkpoints'] += (int)($model['total_checkpoints'] ?? 0);
            }
        }
        if ($combined['total_score'] <= 0) return null;
        foreach ($combined['_models'] as &$model) $model['percentage'] = round(($model['obtained_score'] / $model['total_score']) * 100, 2);
        unset($model);
        return ['percentage' => round(($combined['obtained_score'] / $combined['total_score']) * 100, 2), 'obtained_score' => $combined['obtained_score'], 'total_score' => $combined['total_score'], 'category' => null, 'models' => array_values($combined['_models']), 'completed_classes_departments' => count($scores)];
    }

    /** Calculates healthcare Area of Concern scores from saved assessment responses. */
    private static function healthcareAreaScore(mysqli $con, array $assessmentIds, string $frameworkCode): ?array
    {
        $assessmentIds = array_values(array_unique(array_filter(array_map('intval', $assessmentIds))));
        if (!$assessmentIds) return null;
        $placeholders = implode(',', array_fill(0, count($assessmentIds), '?'));
        $types = str_repeat('i', count($assessmentIds));
        $rows = self::rows($con, "SELECT checkpoint_id, COALESCE(SUM(score), 0) AS obtained_score, COALESCE(SUM(max_score), 0) AS total_score, COUNT(*) AS answered_checkpoints FROM assessment_response WHERE assessment_id IN ({$placeholders}) GROUP BY checkpoint_id", $types, $assessmentIds);
        $areas = self::frameworkCheckpointDomains($frameworkCode);
        $models = [];
        $obtained = 0.0;
        $possible = 0.0;
        foreach ($rows as $row) {
            $area = $areas[(int)($row['checkpoint_id'] ?? 0)] ?? '';
            $total = (float)($row['total_score'] ?? 0);
            if ($area === '' || $total <= 0) continue;
            if (!isset($models[$area])) {
                $models[$area] = ['model_name' => $area, 'obtained_score' => 0.0, 'total_score' => 0.0, 'answered_checkpoints' => 0, 'total_checkpoints' => 0, 'category' => null];
            }
            $models[$area]['obtained_score'] += (float)($row['obtained_score'] ?? 0);
            $models[$area]['total_score'] += $total;
            $models[$area]['answered_checkpoints'] += (int)($row['answered_checkpoints'] ?? 0);
            $models[$area]['total_checkpoints'] += 1;
            $obtained += (float)($row['obtained_score'] ?? 0);
            $possible += $total;
        }
        if ($possible <= 0) return null;
        foreach ($models as &$model) {
            $model['percentage'] = round(($model['obtained_score'] / $model['total_score']) * 100, 2);
        }
        unset($model);
        return ['percentage' => round(($obtained / $possible) * 100, 2), 'obtained_score' => $obtained, 'total_score' => $possible, 'category' => null, 'models' => array_values($models), 'completed_classes_departments' => count($assessmentIds)];
    }

    /** Calculates one healthcare Area of Concern scorecard for a completed round. */
    private static function healthcareRoundAreaScore(mysqli $con, int $roundId, string $frameworkCode): ?array
    {
        if ($roundId <= 0) return null;
        $rows = self::rows($con, "SELECT assessment_id FROM assessment_master WHERE round_id = ? AND UPPER(status) = 'COMPLETED'", 'i', [$roundId]);
        return self::healthcareAreaScore($con, array_column($rows, 'assessment_id'), $frameworkCode);
    }

    /** Whole School/Facility category for one round, based on completed classes/departments. */
    private static function roundModelCategory(mysqli $con, int $roundId, string $frameworkCode, int $facTypeId): ?array
    {
        if ($roundId <= 0) return null;
        $rows = self::rows($con, "SELECT a.assessment_id, d.dept_id
            FROM assessment_master a JOIN assessment_department d ON d.assessment_id = a.assessment_id
            WHERE a.round_id = ? AND a.framework_code = ? AND UPPER(a.status) = 'COMPLETED' AND d.is_active = 1 AND UPPER(d.status) = 'COMPLETED'",
            'is', [$roundId, $frameworkCode]);
        $byAssessment = [];
        foreach ($rows as $row) $byAssessment[(int)$row['assessment_id']][] = (int)$row['dept_id'];
        $scores = [];
        $domainValues = [];
        foreach ($byAssessment as $assessmentId => $deptIds) {
            $score = self::assessmentModelCategory($con, $assessmentId, $frameworkCode, $facTypeId, $deptIds);
            if ($score !== null) {
                $scores[] = $score['percentage'];
                foreach (($score['models'] ?? []) as $domain) {
                    $name = (string)($domain['model_name'] ?? '');
                    if ($name !== '') {
                        if (!isset($domainValues[$name])) $domainValues[$name] = ['obtained' => 0.0, 'possible' => 0.0];
                        $domainValues[$name]['obtained'] += (float)($domain['obtained_score'] ?? 0);
                        $domainValues[$name]['possible'] += (float)($domain['total_score'] ?? 0);
                    }
                }
            }
        }
        if (!$scores) return null;
        $roundObtained = 0.0;
        $roundPossible = 0.0;
        foreach ($domainValues as $values) {
            $roundObtained += (float)$values['obtained'];
            $roundPossible += (float)$values['possible'];
        }
        $percentage = $roundPossible > 0 ? round(($roundObtained / $roundPossible) * 100, 2) : 0.0;
        $policyPath = __DIR__ . '/../config/scoring/' . basename($frameworkCode) . '.json';
        $policy = is_file($policyPath) ? json_decode((string)file_get_contents($policyPath), true) : [];
        $category = null;
        foreach (($policy['performance_levels'] ?? []) as $level) {
            $min = isset($level['min_percent']) ? (float)$level['min_percent'] : null;
            $max = isset($level['max_percent']) ? (float)$level['max_percent'] : null;
            if (($min === null || (($level['min_inclusive'] ?? true) ? $percentage >= $min : $percentage > $min)) &&
                ($max === null || (($level['max_inclusive'] ?? true) ? $percentage <= $max : $percentage < $max))) {
                $category = ['name' => $level['name'] ?? '', 'points' => (int)($level['points'] ?? 0)]; break;
            }
        }
        $domains = [];
        foreach ($domainValues as $name => $values) {
            $domainPercentage = $values['possible'] > 0 ? round(($values['obtained'] / $values['possible']) * 100, 2) : 0;
            $domainCategory = null;
            foreach (($policy['performance_levels'] ?? []) as $level) {
                $min = isset($level['min_percent']) ? (float)$level['min_percent'] : null;
                $max = isset($level['max_percent']) ? (float)$level['max_percent'] : null;
                if (($min === null || (($level['min_inclusive'] ?? true) ? $domainPercentage >= $min : $domainPercentage > $min)) &&
                    ($max === null || (($level['max_inclusive'] ?? true) ? $domainPercentage <= $max : $domainPercentage < $max))) {
                    $domainCategory = ['name' => $level['name'] ?? '', 'points' => (int)($level['points'] ?? 0)]; break;
                }
            }
            $domains[] = ['model_name' => $name, 'percentage' => $domainPercentage, 'obtained_score' => $values['obtained'], 'total_score' => $values['possible'], 'category' => $domainCategory];
        }
        return ['percentage' => $percentage, 'obtained_score' => $roundObtained, 'total_score' => $roundPossible, 'category' => $category, 'models' => $domains, 'completed_classes_departments' => count($scores)];
    }

    /**
     * Returns CQI for the latest completed assessment only. An action plan is
     * expected only after the facility has completed its checklist; older plans
     * remain historical and never change the current CQI result.
     */
    public static function cqiSummary(mysqli $con, array $filters = []): array
    {
        $where = self::actionPlanWhere($con, $filters);
        $today = date('Y-m-d');
        $dueSoon = date('Y-m-d', strtotime('+7 days'));
        $pagination = self::pagination($filters);

        $latestAssessments = self::rows($con, "
            SELECT a.assessment_id, a.fac_id_fk, a.assessment_name, a.status AS assessment_status,
                   COALESCE(f.fac_name, '') AS fac_name, COALESCE(f.Dist_Name, '') AS district,
                   COALESCE(f.Block_Name, '') AS block,
                   COALESCE(CAST(f.NIN_no AS CHAR), '') AS nin_no,
                   f.Health_facilty_type AS facility_type_id,
                   COALESCE(NULLIF(ft.fac_type_name, ''), CONCAT('Facility type ', COALESCE(f.Health_facilty_type, 'Unspecified'))) AS facility_type
            FROM assessment_master a
            INNER JOIN (
                SELECT fac_id_fk, MAX(assessment_id) AS latest_assessment_id
                FROM assessment_master
                WHERE UPPER(COALESCE(status, '')) = 'COMPLETED'
                GROUP BY fac_id_fk
            ) latest ON latest.fac_id_fk = a.fac_id_fk AND latest.latest_assessment_id = a.assessment_id
            -- CQI is facility-based. Exclude migrated assessment records whose
            -- facility ID is no longer present in the current facility master.
            INNER JOIN facilities f ON f.fac_id = a.fac_id_fk
            LEFT JOIN facilities_type ft ON ft.fac_type_id = f.Health_facilty_type
            {$where['sql']}
              AND UPPER(COALESCE(a.status, '')) = 'COMPLETED'
            ORDER BY f.Dist_Name, f.Block_Name, f.fac_name, a.assessment_id DESC
        ", $where['types'], $where['params']);

        // Fill any incomplete facility attributes from the dashboard master
        // before calculating type-wise CQI totals.
        $facilityMasterById = self::facilitiesById();
        foreach ($latestAssessments as &$assessment) {
            $masterFacility = $facilityMasterById[(int)($assessment['fac_id_fk'] ?? 0)] ?? [];
            if (!$masterFacility) {
                continue;
            }

            foreach ([
                'fac_name' => 'fac_name',
                'district' => 'Dist_Name',
                'block' => 'Block_Name',
                'nin_no' => 'NIN_no'
            ] as $assessmentField => $masterField) {
                if (trim((string)($assessment[$assessmentField] ?? '')) === '') {
                    $assessment[$assessmentField] = (string)($masterFacility[$masterField] ?? '');
                }
            }
            if ((int)($assessment['facility_type_id'] ?? 0) <= 0) {
                $assessment['facility_type_id'] = (int)($masterFacility['Health_facilty_type'] ?? $masterFacility['fac_type_id'] ?? 0);
            }
        }
        unset($assessment);

        $assessmentIds = array_values(array_filter(array_map(static fn(array $row): int => (int)($row['assessment_id'] ?? 0), $latestAssessments)));
        $plansByAssessment = [];
        $responsesByAssessment = [];
        if ($assessmentIds && self::tableExists($con, 'assessment_action_plan')) {
            $placeholders = implode(',', array_fill(0, count($assessmentIds), '?'));
            $planRows = self::rows($con, "
                SELECT ap.assessment_id,
                    COUNT(*) AS total_action_plans,
                    SUM(CASE WHEN UPPER(COALESCE(ap.status, '')) IN ('COMPLETED','CLOSED') THEN 1 ELSE 0 END) AS completed,
                    SUM(CASE WHEN UPPER(COALESCE(ap.status, '')) = 'CLOSED' THEN 1 ELSE 0 END) AS closed_action_plans,
                    SUM(CASE WHEN UPPER(TRIM(COALESCE(ap.achievability, ''))) = 'ACHIEVABLE' THEN 1 ELSE 0 END) AS achievable_action_plans,
                    SUM(CASE WHEN REPLACE(UPPER(TRIM(COALESCE(ap.achievability, ''))), ' ', '_') IN ('NON_ACHIEVABLE','NOT_ACHIEVABLE') THEN 1 ELSE 0 END) AS non_achievable_action_plans,
                    SUM(CASE WHEN UPPER(COALESCE(ap.status, '')) NOT IN ('COMPLETED','CLOSED') THEN 1 ELSE 0 END) AS pending,
                    SUM(CASE WHEN ap.target_date IS NOT NULL AND ap.target_date < ? AND UPPER(COALESCE(ap.status, '')) NOT IN ('COMPLETED','CLOSED') THEN 1 ELSE 0 END) AS overdue,
                    SUM(CASE WHEN ap.target_date BETWEEN ? AND ? AND UPPER(COALESCE(ap.status, '')) NOT IN ('COMPLETED','CLOSED') THEN 1 ELSE 0 END) AS due_soon,
                    SUM(CASE WHEN UPPER(COALESCE(ap.priority, 'MEDIUM')) = 'HIGH' AND UPPER(COALESCE(ap.status, '')) NOT IN ('COMPLETED','CLOSED') THEN 1 ELSE 0 END) AS high_priority_pending,
                    SUM(CASE WHEN (ap.responsible_person IS NULL OR TRIM(ap.responsible_person) = '') AND UPPER(COALESCE(ap.status, '')) NOT IN ('COMPLETED','CLOSED') THEN 1 ELSE 0 END) AS unassigned_pending,
                    SUM(CASE WHEN ap.achievability IS NOT NULL AND TRIM(ap.achievability) <> '' THEN 1 ELSE 0 END) AS achievability_updated,
                    SUM(CASE WHEN ap.revised_score IS NOT NULL THEN 1 ELSE 0 END) AS revised_score_updated,
                    MIN(CASE WHEN UPPER(COALESCE(ap.status, '')) NOT IN ('COMPLETED','CLOSED') THEN ap.target_date END) AS next_target_date,
                    MAX(ap.updated_on) AS last_updated_on
                FROM assessment_action_plan ap
                WHERE ap.assessment_id IN ({$placeholders})
                GROUP BY ap.assessment_id
            ", 'sss' . str_repeat('i', count($assessmentIds)), array_merge([$today, $today, $dueSoon], $assessmentIds));
            foreach ($planRows as $planRow) $plansByAssessment[(int)$planRow['assessment_id']] = $planRow;
        }
        if ($assessmentIds && self::tableExists($con, 'assessment_response')) {
            $placeholders = implode(',', array_fill(0, count($assessmentIds), '?'));
            if (self::tableExists($con, 'dashboard_facility_assessment_cache')) {
                // The state dashboard cache is refreshed on its scheduled cycle.
                // Reading its pre-calculated response totals avoids re-scanning the
                // very large response table each time this CQI page is opened.
                $responseRows = self::rows($con, "
                    SELECT assessment_id,
                        response_zero AS score_zero_count,
                        response_one AS score_one_count
                    FROM dashboard_facility_assessment_cache
                    WHERE assessment_id IN ({$placeholders})
                ", str_repeat('i', count($assessmentIds)), $assessmentIds);
            } else {
                $hasCqiResponseValue = self::columnExists($con, 'assessment_response', 'cqi_response_value');
                $scoreZeroCondition = $hasCqiResponseValue
                    ? 'ar.cqi_response_value = 0'
                    : "TRIM(COALESCE(ar.response_value, '')) = '0'";
                $scoreOneCondition = $hasCqiResponseValue
                    ? 'ar.cqi_response_value = 1'
                    : "TRIM(COALESCE(ar.response_value, '')) = '1'";
                $responseRows = self::rows($con, "
                    SELECT ar.assessment_id,
                        SUM(CASE WHEN {$scoreZeroCondition} THEN 1 ELSE 0 END) AS score_zero_count,
                        SUM(CASE WHEN {$scoreOneCondition} THEN 1 ELSE 0 END) AS score_one_count
                    FROM assessment_response ar
                    WHERE ar.assessment_id IN ({$placeholders})
                    GROUP BY ar.assessment_id
                ", str_repeat('i', count($assessmentIds)), $assessmentIds);
            }
            foreach ($responseRows as $responseRow) $responsesByAssessment[(int)$responseRow['assessment_id']] = $responseRow;
        }

        $summary = [
            // Keep facilities_submitted as a compatibility alias. The UI uses
            // the explicit completed-checklist name below.
            'facilities_submitted' => count($latestAssessments),
            'facilities_completed_checklist' => count($latestAssessments),
            'facilities_submitted_for_action_plan' => 0,
            'facilities_with_submitted_action_plan' => 0,
            'facilities_with_action_plan_created_not_closed' => 0,
            'facilities_with_closed_action_plan' => 0,
            'facilities_action_plan_not_started' => 0,
            'facilities_action_plan_not_required' => 0,
            'facilities_action_plan_completed' => 0,
            'facilities_action_plan_closed' => 0,
            'action_plans_created' => 0,
            'action_plan_not_created' => 0,
            'facilities_completed' => 0,
            'closed_action_plans' => 0,
            'achievable_action_plans' => 0,
            'non_achievable_action_plans' => 0,
            'pending' => 0,
            'overdue' => 0,
            'high_priority_pending' => 0,
            'unassigned_pending' => 0
        ];
        $facilityTypes = [];
        $facilityTypeMap = self::facilityTypeMap();
        foreach ($latestAssessments as &$assessment) {
            $plan = $plansByAssessment[(int)$assessment['assessment_id']] ?? [];
            $responses = $responsesByAssessment[(int)$assessment['assessment_id']] ?? [];
            foreach (['total_action_plans', 'completed', 'closed_action_plans', 'achievable_action_plans', 'non_achievable_action_plans', 'pending', 'overdue', 'due_soon', 'high_priority_pending', 'unassigned_pending', 'achievability_updated', 'revised_score_updated'] as $key) $assessment[$key] = (int)($plan[$key] ?? 0);
            $assessment['score_zero_count'] = (int)($responses['score_zero_count'] ?? 0);
            $assessment['score_one_count'] = (int)($responses['score_one_count'] ?? 0);
            $assessment['next_target_date'] = $plan['next_target_date'] ?? null;
            $assessment['last_updated_on'] = $plan['last_updated_on'] ?? null;
            $totalPlans = (int)$assessment['total_action_plans'];
            $assessment['action_plans_required'] = $assessment['score_zero_count'] + $assessment['score_one_count'];
            $assessment['pending_action_plan_creation'] = max(0, $assessment['action_plans_required'] - $totalPlans);
            $summary['action_plans_created'] += $totalPlans;
            if ($totalPlans === 0) $summary['action_plan_not_created']++;
            // Workflow counts: the facility has submitted an action plan as
            // soon as it has created at least one plan. A checklist with a
            // 0/1 response needs an action plan; if none exists, it is not
            // started. A facility is closed only when every created plan is
            // explicitly CLOSED.
            $assessment['action_plan_submitted'] = $totalPlans > 0;
            $assessment['submitted_for_action_plan'] = $assessment['action_plans_required'] > 0;
            $assessment['action_plan_not_started'] = $assessment['action_plans_required'] > 0 && $totalPlans === 0;
            $assessment['action_plan_not_required'] = $assessment['action_plans_required'] === 0 && $totalPlans === 0;
            $assessment['action_plan_closed'] = $totalPlans > 0 && (int)$assessment['closed_action_plans'] === $totalPlans;
            $assessment['action_plan_created_not_closed'] = $totalPlans > 0 && !$assessment['action_plan_closed'];
            if ($assessment['action_plan_submitted']) $summary['facilities_with_submitted_action_plan']++;
            if ($assessment['submitted_for_action_plan']) $summary['facilities_submitted_for_action_plan']++;
            if ($assessment['action_plan_not_started']) $summary['facilities_action_plan_not_started']++;
            if ($assessment['action_plan_not_required']) $summary['facilities_action_plan_not_required']++;
            if ($assessment['action_plan_created_not_closed']) $summary['facilities_with_action_plan_created_not_closed']++;
            if ($assessment['action_plan_closed']) $summary['facilities_with_closed_action_plan']++;
            // Facility-level action-plan outcomes for the latest assessment.
            // Completed includes plans in COMPLETED or CLOSED status; closed is
            // stricter and requires every plan to be explicitly CLOSED.
            $assessment['action_plan_completed'] = $totalPlans > 0 && (int)$assessment['pending'] === 0;
            if ($assessment['action_plan_completed']) $summary['facilities_action_plan_completed']++;
            if ($assessment['action_plan_closed']) $summary['facilities_action_plan_closed']++;
            // CQI is complete only after every action plan for the facility's
            // latest completed assessment is closed, classified as achievable
            // or non-achievable, and has a revised score recorded.
            $assessment['cqi_completed'] = $totalPlans > 0
                && (int)$assessment['pending'] === 0
                && (int)$assessment['achievability_updated'] === $totalPlans
                && (int)$assessment['revised_score_updated'] === $totalPlans;
            if ($assessment['cqi_completed']) $summary['facilities_completed']++;
            // The legacy lookup table is incomplete in this installation.  Use the
            // maintained master mapping so numeric labels such as "Facility type 8"
            // are shown to users as their actual facility type (for example, HWC).
            $facilityTypeId = (int)($assessment['facility_type_id'] ?? 0);
            $facilityType = trim((string)($assessment['facility_type'] ?? ''));
            if ($facilityTypeId > 0 && isset($facilityTypeMap[$facilityTypeId])) {
                $facilityType = $facilityTypeMap[$facilityTypeId];
            }
            // These are orphaned migrated assessments: their facility ID is
            // absent from every current facility master. Say so clearly rather
            // than presenting it as an unknown clinical facility type.
            if ($facilityTypeId <= 0 && ($facilityType === '' || strcasecmp($facilityType, 'Facility type Unspecified') === 0)) {
                $facilityType = 'Facility details unavailable';
            }
            $facilityType = $facilityType ?: 'Facility details unavailable';
            // Use the resolved master label in both the on-screen row and CSV
            // export, rather than retaining labels such as "Facility type 8".
            $assessment['facility_type'] = $facilityType;
            if (!isset($facilityTypes[$facilityType])) {
                $facilityTypes[$facilityType] = [
                    'facility_type' => $facilityType,
                    'facilities_submitted' => 0,
                    'facilities_completed_checklist' => 0,
                    'facilities_submitted_for_action_plan' => 0,
                    'facilities_with_submitted_action_plan' => 0,
                    'facilities_with_action_plan_created_not_closed' => 0,
                    'facilities_with_closed_action_plan' => 0,
                    'facilities_action_plan_not_started' => 0,
                    'facilities_action_plan_not_required' => 0,
                    'facilities_action_plan_completed' => 0,
                    'facilities_action_plan_closed' => 0,
                    'action_plans_created' => 0,
                    'action_plan_not_created' => 0,
                    'facilities_completed' => 0
                ];
            }
            $facilityTypes[$facilityType]['facilities_submitted']++;
            $facilityTypes[$facilityType]['facilities_completed_checklist']++;
            if ($assessment['submitted_for_action_plan']) $facilityTypes[$facilityType]['facilities_submitted_for_action_plan']++;
            if ($assessment['action_plan_submitted']) $facilityTypes[$facilityType]['facilities_with_submitted_action_plan']++;
            if ($assessment['action_plan_created_not_closed']) $facilityTypes[$facilityType]['facilities_with_action_plan_created_not_closed']++;
            if ($assessment['action_plan_closed']) $facilityTypes[$facilityType]['facilities_with_closed_action_plan']++;
            if ($assessment['action_plan_not_started']) $facilityTypes[$facilityType]['facilities_action_plan_not_started']++;
            if ($assessment['action_plan_not_required']) $facilityTypes[$facilityType]['facilities_action_plan_not_required']++;
            if ($assessment['action_plan_completed']) $facilityTypes[$facilityType]['facilities_action_plan_completed']++;
            if ($assessment['action_plan_closed']) $facilityTypes[$facilityType]['facilities_action_plan_closed']++;
            $facilityTypes[$facilityType]['action_plans_created'] += $totalPlans;
            if ($totalPlans === 0) $facilityTypes[$facilityType]['action_plan_not_created']++;
            if ($assessment['cqi_completed']) $facilityTypes[$facilityType]['facilities_completed']++;
            foreach (['closed_action_plans', 'achievable_action_plans', 'non_achievable_action_plans', 'pending', 'overdue', 'high_priority_pending', 'unassigned_pending'] as $key) $summary[$key] += (int)$assessment[$key];
        }
        unset($assessment);

        // Created-but-not-closed is the remaining part of the action-plan
        // workflow after fully closed facilities are removed. Calculate from
        // the two displayed counts to keep every KPI and type split reconciled.
        $summary['facilities_with_action_plan_created_not_closed'] = max(
            0,
            $summary['facilities_with_submitted_action_plan'] - $summary['facilities_with_closed_action_plan']
        );
        foreach ($facilityTypes as &$facilityTypeSummary) {
            $facilityTypeSummary['facilities_with_action_plan_created_not_closed'] = max(
                0,
                (int)$facilityTypeSummary['facilities_with_submitted_action_plan']
                    - (int)$facilityTypeSummary['facilities_with_closed_action_plan']
            );
        }
        unset($facilityTypeSummary);

        $facilityTypeBreakdown = array_values($facilityTypes);
        usort($facilityTypeBreakdown, static fn(array $a, array $b): int => $b['facilities_submitted'] <=> $a['facilities_submitted']);
        $exportAll = (string)($filters['export_all'] ?? '') === '1';
        $pageRows = $exportAll
            ? $latestAssessments
            : array_slice($latestAssessments, $pagination['offset'], $pagination['per_page']);
        return $summary + [
            'facilities_with_action_plan' => $summary['facilities_submitted'] - $summary['action_plan_not_created'],
            'total_action_plans' => $summary['action_plans_created'],
            'completed' => $summary['facilities_completed'],
            'facility_type_breakdown' => $facilityTypeBreakdown,
            'pagination' => $exportAll
                ? self::paginationMeta(['page' => 1, 'per_page' => max(1, count($latestAssessments)), 'offset' => 0], count($latestAssessments))
                : self::paginationMeta($pagination, count($latestAssessments)),
            'rows' => $pageRows
        ];
    }

    /** Legacy all-assessment CQI aggregation retained for historical reports. */
    private static function legacyCqiSummary(mysqli $con, array $filters = []): array
    {
        if (!self::tableExists($con, 'assessment_action_plan')) {
            return ['facilities_with_action_plan' => 0, 'total_action_plans' => 0, 'completed' => 0, 'pending' => 0, 'overdue' => 0, 'due_soon' => 0, 'high_priority_pending' => 0, 'unassigned_pending' => 0, 'rows' => []];
        }

        $where = self::actionPlanWhere($con, $filters);
        $today = date('Y-m-d');
        $dueSoon = date('Y-m-d', strtotime('+7 days'));
        $pagination = self::pagination($filters);
        $page = $pagination['page'];
        $perPage = $pagination['per_page'];
        $offset = $pagination['offset'];
        $row = self::one($con, "
            SELECT
                COUNT(*) AS facilities_with_action_plan,
                COALESCE(SUM(facility_total_action_plans), 0) AS total_action_plans,
                SUM(CASE WHEN facility_pending = 0 THEN 1 ELSE 0 END) AS completed,
                SUM(CASE WHEN facility_pending > 0 THEN 1 ELSE 0 END) AS pending,
                SUM(CASE WHEN facility_overdue > 0 THEN 1 ELSE 0 END) AS overdue,
                COALESCE(SUM(facility_due_soon), 0) AS due_soon,
                COALESCE(SUM(facility_high_priority_pending), 0) AS high_priority_pending,
                COALESCE(SUM(facility_unassigned_pending), 0) AS unassigned_pending
            FROM (
                SELECT
                    a.fac_id_fk,
                    COUNT(*) AS facility_total_action_plans,
                    SUM(CASE WHEN UPPER(COALESCE(ap.status, '')) NOT IN ('COMPLETED','CLOSED') THEN 1 ELSE 0 END) AS facility_pending,
                    SUM(CASE WHEN ap.target_date IS NOT NULL AND ap.target_date < ? AND UPPER(COALESCE(ap.status, '')) NOT IN ('COMPLETED','CLOSED') THEN 1 ELSE 0 END) AS facility_overdue,
                    SUM(CASE WHEN ap.target_date BETWEEN ? AND ? AND UPPER(COALESCE(ap.status, '')) NOT IN ('COMPLETED','CLOSED') THEN 1 ELSE 0 END) AS facility_due_soon,
                    SUM(CASE WHEN UPPER(COALESCE(ap.priority, 'MEDIUM')) = 'HIGH' AND UPPER(COALESCE(ap.status, '')) NOT IN ('COMPLETED','CLOSED') THEN 1 ELSE 0 END) AS facility_high_priority_pending,
                    SUM(CASE WHEN (ap.responsible_person IS NULL OR TRIM(ap.responsible_person) = '') AND UPPER(COALESCE(ap.status, '')) NOT IN ('COMPLETED','CLOSED') THEN 1 ELSE 0 END) AS facility_unassigned_pending
                FROM assessment_action_plan ap
                LEFT JOIN assessment_master a ON a.assessment_id = ap.assessment_id
                LEFT JOIN facilities f ON f.fac_id = a.fac_id_fk
                {$where['sql']}
                GROUP BY a.fac_id_fk
            ) facility_cqi
        ", 'sss' . $where['types'], array_merge([$today, $today, $dueSoon], $where['params']));

        $detailTotal = self::one($con, "
            SELECT COUNT(*) AS row_count
            FROM (
                SELECT a.fac_id_fk, a.assessment_id
                FROM assessment_action_plan ap
                LEFT JOIN assessment_master a ON a.assessment_id = ap.assessment_id
                LEFT JOIN facilities f ON f.fac_id = a.fac_id_fk
                {$where['sql']}
                GROUP BY a.fac_id_fk, a.assessment_id
            ) grouped_cqi
        ", $where['types'], $where['params']);

        $rows = self::rows($con, "
            SELECT
                a.fac_id_fk,
                f.fac_name,
                f.Dist_Name AS district,
                f.Block_Name AS block,
                a.assessment_id,
                a.assessment_name,
                a.status AS assessment_status,
                COUNT(*) AS total_action_plans,
                SUM(CASE WHEN UPPER(COALESCE(ap.status, '')) IN ('COMPLETED','CLOSED') THEN 1 ELSE 0 END) AS completed,
                SUM(CASE WHEN UPPER(COALESCE(ap.status, '')) NOT IN ('COMPLETED','CLOSED') THEN 1 ELSE 0 END) AS pending,
                SUM(CASE WHEN ap.target_date IS NOT NULL AND ap.target_date < ? AND UPPER(COALESCE(ap.status, '')) NOT IN ('COMPLETED','CLOSED') THEN 1 ELSE 0 END) AS overdue,
                SUM(CASE WHEN ap.target_date BETWEEN ? AND ? AND UPPER(COALESCE(ap.status, '')) NOT IN ('COMPLETED','CLOSED') THEN 1 ELSE 0 END) AS due_soon,
                SUM(CASE WHEN UPPER(COALESCE(ap.priority, 'MEDIUM')) = 'HIGH' AND UPPER(COALESCE(ap.status, '')) NOT IN ('COMPLETED','CLOSED') THEN 1 ELSE 0 END) AS high_priority_pending,
                SUM(CASE WHEN (ap.responsible_person IS NULL OR TRIM(ap.responsible_person) = '') AND UPPER(COALESCE(ap.status, '')) NOT IN ('COMPLETED','CLOSED') THEN 1 ELSE 0 END) AS unassigned_pending,
                MIN(ap.target_date) AS next_target_date,
                MAX(ap.updated_on) AS last_updated_on
            FROM assessment_action_plan ap
            LEFT JOIN assessment_master a ON a.assessment_id = ap.assessment_id
            LEFT JOIN facilities f ON f.fac_id = a.fac_id_fk
            {$where['sql']}
            GROUP BY
                a.fac_id_fk,
                f.fac_name,
                f.Dist_Name,
                f.Block_Name,
                a.assessment_id,
                a.assessment_name,
                a.status
            ORDER BY f.Dist_Name, f.fac_name, a.assessment_id DESC
            LIMIT ? OFFSET ?
        ", 'sss' . $where['types'] . 'ii', array_merge([$today, $today, $dueSoon], $where['params'], [$perPage, $offset]));

        return [
            'facilities_with_action_plan' => (int)($row['facilities_with_action_plan'] ?? 0),
            'total_action_plans' => (int)($row['total_action_plans'] ?? 0),
            'completed' => (int)($row['completed'] ?? 0),
            'pending' => (int)($row['pending'] ?? 0),
            'overdue' => (int)($row['overdue'] ?? 0),
            'due_soon' => (int)($row['due_soon'] ?? 0),
            'high_priority_pending' => (int)($row['high_priority_pending'] ?? 0),
            'unassigned_pending' => (int)($row['unassigned_pending'] ?? 0),
            'pagination' => self::paginationMeta($pagination, (int)($detailTotal['row_count'] ?? 0)),
            'rows' => $rows
        ];
    }

    /**
     * Handles performance summary processing for this API workflow.
     */
    public static function performanceSummary(mysqli $con, array $filters = []): array
    {
        if (!self::tableExists($con, 'performance_entries')) {
            return ['summary' => ['facilities' => 0, 'facilities_with_kpi' => 0, 'facilities_with_outcome' => 0, 'facilities_with_both' => 0, 'performance_entries' => 0, 'submitted_months' => 0, 'completed' => 0, 'in_progress' => 0, 'kpi_entries' => 0, 'outcome_entries' => 0], 'pagination' => self::paginationMeta(self::pagination($filters), 0), 'rows' => []];
        }

        $where = self::performanceWhere($con, $filters);
        $pagination = self::pagination($filters);
        $page = $pagination['page'];
        $perPage = $pagination['per_page'];
        $offset = $pagination['offset'];

        $summary = self::one($con, "
            SELECT
                COUNT(DISTINCT pe.fac_id) AS facilities,
                SUM(CASE WHEN pe.indicator_type = 'KPI' THEN 1 ELSE 0 END) AS kpi_entries,
                SUM(CASE WHEN pe.indicator_type = 'OUTCOME' THEN 1 ELSE 0 END) AS outcome_entries,
                COUNT(*) AS performance_entries,
                COUNT(DISTINCT CONCAT(pe.fac_id, '-', pe.entry_year, '-', LPAD(pe.entry_month, 2, '0'))) AS submitted_months
            FROM performance_entries pe
            LEFT JOIN facilities f ON f.fac_id = pe.fac_id
            {$where['sql']}
        ", $where['types'], $where['params']);

        $months = self::rows($con, "
            SELECT
                CONCAT(pe.entry_year, '-', LPAD(pe.entry_month, 2, '0')) AS period,
                SUM(CASE WHEN pe.indicator_type = 'KPI' THEN 1 ELSE 0 END) AS kpi_entries,
                SUM(CASE WHEN pe.indicator_type = 'OUTCOME' THEN 1 ELSE 0 END) AS outcome_entries,
                COUNT(*) AS performance_entries,
                COUNT(DISTINCT pe.fac_id) AS facilities
            FROM performance_entries pe
            LEFT JOIN facilities f ON f.fac_id = pe.fac_id
            {$where['sql']}
            GROUP BY pe.entry_year, pe.entry_month
            ORDER BY pe.entry_year DESC, pe.entry_month DESC
            LIMIT 12
        ", $where['types'], $where['params']);

        $total = self::one($con, "
            SELECT
                COUNT(*) AS row_count,
                SUM(CASE WHEN facility_performance.kpi_entries > 0 AND facility_performance.outcome_entries = 0 THEN 1 ELSE 0 END) AS facilities_with_kpi,
                SUM(CASE WHEN facility_performance.kpi_entries = 0 AND facility_performance.outcome_entries > 0 THEN 1 ELSE 0 END) AS facilities_with_outcome,
                SUM(CASE WHEN facility_performance.kpi_entries > 0 AND facility_performance.outcome_entries > 0 THEN 1 ELSE 0 END) AS facilities_with_both
            FROM (
                SELECT
                    pe.fac_id,
                    SUM(CASE WHEN pe.indicator_type = 'KPI' THEN 1 ELSE 0 END) AS kpi_entries,
                    SUM(CASE WHEN pe.indicator_type = 'OUTCOME' THEN 1 ELSE 0 END) AS outcome_entries
                FROM performance_entries pe
                LEFT JOIN facilities f ON f.fac_id = pe.fac_id
                {$where['sql']}
                GROUP BY pe.fac_id
            ) facility_performance
        ", $where['types'], $where['params']);

        $rows = self::rows($con, "
            SELECT
                pe.fac_id,
                COALESCE(f.fac_name, '') AS fac_name,
                COALESCE(f.Dist_Name, '') AS district,
                COALESCE(f.Block_Name, '') AS block,
                f.Health_facilty_type AS facility_type_id,
                SUM(CASE WHEN pe.indicator_type = 'KPI' THEN 1 ELSE 0 END) AS kpi_entries,
                SUM(CASE WHEN pe.indicator_type = 'OUTCOME' THEN 1 ELSE 0 END) AS outcome_entries,
                COUNT(*) AS performance_entries,
                COUNT(DISTINCT CONCAT(pe.entry_year, '-', LPAD(pe.entry_month, 2, '0'))) AS months_submitted,
                MAX(CONCAT(pe.entry_year, '-', LPAD(pe.entry_month, 2, '0'))) AS latest_month
            FROM performance_entries pe
            LEFT JOIN facilities f ON f.fac_id = pe.fac_id
            {$where['sql']}
            GROUP BY pe.fac_id, f.fac_name, f.Dist_Name, f.Block_Name, f.Health_facilty_type
            ORDER BY f.Dist_Name, f.Block_Name, f.fac_name
            LIMIT ? OFFSET ?
        ", $where['types'] . 'ii', array_merge($where['params'], [$perPage, $offset]));

        $facilityIds = array_values(array_filter(array_map(fn($row) => (int)($row['fac_id'] ?? 0), $rows)));
        $details = self::performanceDetailsForFacilities($con, $facilityIds, $filters);

        foreach ($rows as &$row) {
            $facilityTypeId = (int)($row['facility_type_id'] ?? 0);
            $rule = PerformanceService::facilityTypeRule($facilityTypeId);
            $effectiveType = PerformanceService::effectivePerformanceType($facilityTypeId);
            $completion = self::performanceCompletionFromDetails(
                $details[(int)($row['fac_id'] ?? 0)] ?? [],
                $effectiveType,
                (string)($row['latest_month'] ?? '')
            );
            $row['facility_type'] = self::facilityTypeMap()[$facilityTypeId] ?? (string)$facilityTypeId;
            $row['rule'] = $rule;
            $row['effective_indicator_type'] = $effectiveType;
            $row['effective_indicator_label'] = $effectiveType === 'OUTCOME' && !empty($rule['outcome_treated_as_kpi']) ? 'Outcome as KPI' : $effectiveType;
            $row['submitted_months'] = (int)($row['months_submitted'] ?? 0);
            $row['latest_submitted_indicators'] = $completion['submitted'];
            $row['expected_indicators'] = $completion['expected'];
            $row['active_departments'] = $completion['departments'];
            $row['completion_status'] = $completion['status'];
            $row['details'] = $details[(int)($row['fac_id'] ?? 0)] ?? [];
        }
        unset($row);

        $facilityScopeTotal = count(self::filteredFacilities($filters));
        $facilitiesSubmitted = (int)($summary['facilities'] ?? 0);

        return [
            'summary' => [
                'facilities' => (int)($summary['facilities'] ?? 0),
                'facilities_with_kpi' => (int)($total['facilities_with_kpi'] ?? 0),
                'facilities_with_outcome' => (int)($total['facilities_with_outcome'] ?? 0),
                'facilities_with_both' => (int)($total['facilities_with_both'] ?? 0),
                'performance_entries' => (int)($summary['performance_entries'] ?? 0),
                'submitted_months' => (int)($summary['submitted_months'] ?? 0),
                'completed' => 0,
                'in_progress' => 0,
                'not_submitted' => max(0, $facilityScopeTotal - $facilitiesSubmitted),
                'kpi_entries' => (int)($summary['kpi_entries'] ?? 0),
                'outcome_entries' => (int)($summary['outcome_entries'] ?? 0)
            ],
            'months' => $months,
            'kpi_submitted' => (int)($summary['kpi_entries'] ?? 0),
            'outcome_submitted' => (int)($summary['outcome_entries'] ?? 0),
            'pagination' => self::paginationMeta($pagination, (int)($total['row_count'] ?? 0)),
            'rows' => $rows
        ];
    }

    /** Returns a submission status without requiring department configuration. */
    private static function performanceCompletion(mysqli $con, int $facilityId, int $facilityTypeId, string $indicatorType, string $period): array
    {
        $submitted = self::performanceLatestSubmittedCount($con, $facilityId, $indicatorType, $period);
        return ['status' => 'SUBMITTED', 'submitted' => $submitted, 'expected' => 0, 'departments' => []];
    }

    /** Builds the page completion count from detail rows already loaded for the facility. */
    private static function performanceCompletionFromDetails(array $details, string $indicatorType, string $period): array
    {
        $submitted = [];
        foreach ($details as $detail) {
            if (strtoupper((string)($detail['indicator_type'] ?? '')) !== strtoupper($indicatorType)) continue;
            if ((string)($detail['period'] ?? '') !== $period) continue;
            $submitted[(int)($detail['indicator_id'] ?? 0)] = true;
        }
        unset($submitted[0]);
        return ['status' => 'SUBMITTED', 'submitted' => count($submitted), 'expected' => 0, 'departments' => []];
    }

    /**
     * Handles performance details for facilities processing for this API workflow.
     */
    private static function performanceDetailsForFacilities(mysqli $con, array $facilityIds, array $filters): array
    {
        if (!$facilityIds) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($facilityIds), '?'));
        $types = str_repeat('i', count($facilityIds));
        $params = $facilityIds;
        $extraWhere = '';

        if (($filters['month'] ?? '') !== '') {
            $extraWhere .= ' AND pe.entry_month = ?';
            $types .= 'i';
            $params[] = (int)$filters['month'];
        }
        if (($filters['year'] ?? '') !== '') {
            $extraWhere .= ' AND pe.entry_year = ?';
            $types .= 'i';
            $params[] = (int)$filters['year'];
        }

        $rows = self::rows($con, "
            SELECT
                pe.fac_id,
                pe.indicator_type,
                pe.dept_id,
                pe.entry_month,
                pe.entry_year,
                pe.indicator_id,
                pe.indicator_code,
                pe.indicator_name,
                pe.formula_id,
                pe.numerator_value,
                pe.denominator_value,
                pe.result_value
            FROM performance_entries pe
            WHERE pe.fac_id IN ({$placeholders})
            {$extraWhere}
            ORDER BY pe.fac_id, pe.entry_year DESC, pe.entry_month DESC, pe.indicator_type, pe.dept_id, pe.indicator_name
            LIMIT 20000
        ", $types, $params);

        $map = [];
        $indicatorLabels = self::performanceIndicatorFieldLabels();
        foreach ($rows as $row) {
            $facId = (int)($row['fac_id'] ?? 0);
            $deptId = (int)($row['dept_id'] ?? 0);
            $type = strtoupper((string)($row['indicator_type'] ?? ''));
            $formulaId = $row['formula_id'] !== null ? (int)$row['formula_id'] : 0;
            $formula = $formulaId > 0 ? FormulaEngine::findFormula($formulaId) : null;
            $labelKey = $type . ':' . (int)($row['indicator_id'] ?? 0);
            $labels = $indicatorLabels[$labelKey] ?? ['numerator' => '', 'denominator' => ''];
            $map[$facId][] = [
                'indicator_type' => $type,
                'department_id' => $deptId,
                'department_name' => $deptId > 0 ? PerformanceService::departmentName($deptId) : '-',
                'period' => sprintf('%04d-%02d', (int)($row['entry_year'] ?? 0), (int)($row['entry_month'] ?? 0)),
                'month' => (int)($row['entry_month'] ?? 0),
                'year' => (int)($row['entry_year'] ?? 0),
                'indicator_id' => (int)($row['indicator_id'] ?? 0),
                'indicator_code' => (string)($row['indicator_code'] ?? ''),
                'indicator_name' => (string)($row['indicator_name'] ?? ''),
                'formula_id' => $formulaId ?: null,
                'formula_text' => (string)($formula['source_expression'] ?? $formula['expression'] ?? ''),
                'numerator_label' => $labels['numerator'],
                'denominator_label' => $labels['denominator'],
                'numerator_value' => $row['numerator_value'],
                'denominator_value' => $row['denominator_value'],
                'result_value' => $row['result_value']
            ];
        }

        return $map;
    }

    /** Returns configured input labels for KPI and Outcome indicators. */
    private static function performanceIndicatorFieldLabels(): array
    {
        static $labels = null;
        if ($labels !== null) return $labels;

        $labels = [];
        $collect = static function (array $node) use (&$collect, &$labels): void {
            if (isset($node['indicator_id'])) {
                $id = (int)$node['indicator_id'];
                $type = strtoupper((string)($node['indicator_type'] ?? ''));
                if ($id > 0 && in_array($type, ['KPI', 'OUTCOME'], true)) {
                    $item = ['numerator' => '', 'denominator' => ''];
                    foreach (($node['fields'] ?? []) as $field) {
                        $fieldName = strtolower((string)($field['field_name'] ?? $field['field_id'] ?? ''));
                        if (in_array($fieldName, ['numerator', 'n'], true)) $item['numerator'] = (string)($field['label'] ?? '');
                        if (in_array($fieldName, ['denominator', 'd'], true)) $item['denominator'] = (string)($field['label'] ?? '');
                    }
                    $labels[$type . ':' . $id] = $item;
                }
            }
            foreach ($node as $value) if (is_array($value)) $collect($value);
        };

        foreach (['outcome.json', 'kpi.json'] as $file) {
            $data = json_decode((string)file_get_contents(__DIR__ . '/../config/performance/' . $file), true);
            if (is_array($data)) $collect($data);
        }
        return $labels;
    }

    /**
     * Handles performance latest submitted count processing for this API workflow.
     */
    private static function performanceLatestSubmittedCount(mysqli $con, int $facilityId, string $indicatorType, string $period): int
    {
        if ($facilityId <= 0 || $period === '') {
            return 0;
        }

        [$year, $month] = array_pad(explode('-', $period), 2, 0);
        $year = (int)$year;
        $month = (int)$month;

        if ($year <= 0 || $month <= 0) {
            return 0;
        }

        return (int)self::scalar($con, "
            SELECT COUNT(DISTINCT indicator_id)
            FROM performance_entries
            WHERE fac_id = ?
              AND indicator_type = ?
              AND entry_year = ?
              AND entry_month = ?
        ", 'isii', [$facilityId, strtoupper($indicatorType), $year, $month]);
    }

    /**
     * Handles facility detail processing for this API workflow.
     */
    public static function facilityDetail(mysqli $con, int $facilityId): array
    {
        if ($facilityId <= 0) {
            return [];
        }

        $facility = self::facilitiesById()[$facilityId] ?? [];
        $assessments = self::tableExists($con, 'assessment_master')
            // Pending assessor records are only unclaimed class-selection
            // drafts. They are not assessments for state monitoring/counts.
            ? self::rows($con, "SELECT * FROM assessment_master WHERE fac_id_fk = ? AND status <> 'PENDING' ORDER BY assessment_id DESC LIMIT 50", 'i', [$facilityId])
            : [];
        $performance = self::tableExists($con, 'performance_entries')
            ? self::rows($con, "SELECT indicator_type, entry_month, entry_year, COUNT(*) AS entries FROM performance_entries WHERE fac_id = ? GROUP BY indicator_type, entry_year, entry_month ORDER BY entry_year DESC, entry_month DESC LIMIT 24", 'i', [$facilityId])
            : [];
        $assessmentSummary = self::facilityAssessmentSummary($con, $facilityId);
        $performanceSummary = self::facilityPerformanceSummary($con, $facilityId);
        $cqiSummary = self::facilityCqiSummary($con, $facilityId);

        return [
            'facility' => $facility,
            'summary' => [
                'assessments' => $assessmentSummary,
                'performance' => $performanceSummary,
                'cqi' => $cqiSummary
            ],
            'assessments' => $assessments,
            'performance' => $performance
        ];
    }

    /**
     * Handles facility hierarchy processing for this API workflow.
     */
    public static function facilityHierarchy(mysqli $con, array $filters = []): array
    {
        $states = [];
        $stateIndex = [];
        $facilities = self::filteredFacilities($filters);
        $latestScores = [];
        $includeFacilityDomains = !empty($filters['include_domains']);
        $requestedFacilityId = $includeFacilityDomains && trim((string)($filters['search'] ?? '')) !== ''
            ? self::resolveFacilityId($con, (string)$filters['search'])
            : 0;
        try {
            $latestScores = self::latestCompletedFacilityScores(
                $con,
                $requestedFacilityId > 0 ? [$requestedFacilityId] : [],
                $includeFacilityDomains
            );
        } catch (Throwable $scoreError) {
            if (class_exists('ErrorHandler')) {
                ErrorHandler::log('School hierarchy score aggregation failed', [
                    'error' => $scoreError->getMessage()
                ]);
            }
            // Hierarchy browsing must remain available even when optional
            // assessment score tables are missing or temporarily unavailable.
        }
        foreach ($facilities as $facility) {
            $stateName = trim((string)($facility['state_name'] ?? 'State'));
            $divisionName = trim((string)($facility['division'] ?? 'Division'));
            $districtName = trim((string)($facility['Dist_Name'] ?? $facility['district'] ?? 'District'));
            $blockName = trim((string)($facility['Block_Name'] ?? $facility['block'] ?? 'Block'));
            $facilityId = (int)($facility['fac_id'] ?? 0);
            $score = $latestScores[$facilityId] ?? null;

            if ($stateName === '') {
                $stateName = 'State';
            }
            if ($divisionName === '') {
                $divisionName = 'Division';
            }
            if ($districtName === '') {
                $districtName = 'District';
            }
            if ($blockName === '') {
                $blockName = 'Block';
            }

            if (!isset($stateIndex[$stateName])) {
                $stateIndex[$stateName] = count($states);
                $states[] = [
                    'name' => $stateName,
                    'count' => 0,
                    '_score' => ['obtained' => 0.0, 'possible' => 0.0, 'framework' => 'saqshi-education'],
                    '_domains' => [],
                    'divisions' => [],
                    '_division_index' => []
                ];
            }

            $stateKey = $stateIndex[$stateName];
            $states[$stateKey]['count']++;

            if (!isset($states[$stateKey]['_division_index'][$divisionName])) {
                $states[$stateKey]['_division_index'][$divisionName] = count($states[$stateKey]['divisions']);
                $states[$stateKey]['divisions'][] = [
                    'name' => $divisionName,
                    'count' => 0,
                    '_score' => ['obtained' => 0.0, 'possible' => 0.0, 'framework' => 'saqshi-education'],
                    '_domains' => [],
                    'districts' => [],
                    '_district_index' => []
                ];
            }

            $divisionKey = $states[$stateKey]['_division_index'][$divisionName];
            $states[$stateKey]['divisions'][$divisionKey]['count']++;

            if (!isset($states[$stateKey]['divisions'][$divisionKey]['_district_index'][$districtName])) {
                $states[$stateKey]['divisions'][$divisionKey]['_district_index'][$districtName] = count($states[$stateKey]['divisions'][$divisionKey]['districts']);
                $states[$stateKey]['divisions'][$divisionKey]['districts'][] = [
                    'name' => $districtName,
                    'count' => 0,
                    '_score' => ['obtained' => 0.0, 'possible' => 0.0, 'framework' => 'saqshi-education'],
                    '_domains' => [],
                    'blocks' => [],
                    '_block_index' => []
                ];
            }

            $districtKey = $states[$stateKey]['divisions'][$divisionKey]['_district_index'][$districtName];
            $states[$stateKey]['divisions'][$divisionKey]['districts'][$districtKey]['count']++;

            if (!isset($states[$stateKey]['divisions'][$divisionKey]['districts'][$districtKey]['_block_index'][$blockName])) {
                $states[$stateKey]['divisions'][$divisionKey]['districts'][$districtKey]['_block_index'][$blockName] = count($states[$stateKey]['divisions'][$divisionKey]['districts'][$districtKey]['blocks']);
                $states[$stateKey]['divisions'][$divisionKey]['districts'][$districtKey]['blocks'][] = [
                    'name' => $blockName,
                    'count' => 0,
                    '_score' => ['obtained' => 0.0, 'possible' => 0.0, 'framework' => 'saqshi-education'],
                    '_domains' => [],
                    'facilities' => []
                ];
            }

            $blockKey = $states[$stateKey]['divisions'][$divisionKey]['districts'][$districtKey]['_block_index'][$blockName];
            $states[$stateKey]['divisions'][$divisionKey]['districts'][$districtKey]['blocks'][$blockKey]['count']++;
            if ($score !== null && (float)($score['total_score'] ?? 0) > 0) {
                self::addHierarchyScore($states[$stateKey], $score);
                self::addHierarchyScore($states[$stateKey]['divisions'][$divisionKey], $score);
                self::addHierarchyScore($states[$stateKey]['divisions'][$divisionKey]['districts'][$districtKey], $score);
                self::addHierarchyScore($states[$stateKey]['divisions'][$divisionKey]['districts'][$districtKey]['blocks'][$blockKey], $score);
            }
            $states[$stateKey]['divisions'][$divisionKey]['districts'][$districtKey]['blocks'][$blockKey]['facilities'][] = [
                'fac_id' => $facilityId,
                'fac_name' => (string)($facility['fac_name'] ?? ''),
                'nin' => (string)($facility['NIN_no'] ?? $facility['nin_no'] ?? ''),
                'facility_type' => self::facilityTypeLabel($facility)
                ,'score_percent' => $score['percentage'] ?? null
                ,'category' => $score['category'] ?? null
                ,'domains' => $includeFacilityDomains ? ($score['models'] ?? []) : []
                ,'standards' => $includeFacilityDomains ? ($score['standards'] ?? []) : []
            ];
        }

        foreach ($states as &$state) {
            self::applyHierarchyCategory($state);
            unset($state['_division_index']);
            foreach ($state['divisions'] as &$division) {
                self::applyHierarchyCategory($division);
                unset($division['_district_index']);
                foreach ($division['districts'] as &$district) {
                    self::applyHierarchyCategory($district);
                    unset($district['_block_index']);
                    foreach ($district['blocks'] as &$block) {
                        self::applyHierarchyCategory($block);
                    }
                    unset($block);
                }
                unset($district);
            }
            unset($division);
        }
        unset($state);

        return [
            'total_facilities' => count($facilities),
            'states' => $states
        ];
    }

    /**
     * Returns the latest completed assessment category count for filtered schools.
     */
    public static function schoolCategorySummary(mysqli $con, array $filters = []): array
    {
        $counts = [
            'Abhilasha' => 0,
            'Pragati' => 0,
            'Jagriti' => 0
        ];
        $latestScores = self::latestCompletedFacilityScores($con);
        $divisionScores = [];
        $districtScores = [];

        foreach (self::filteredFacilities($filters) as $facility) {
            $facilityId = (int)($facility['fac_id'] ?? 0);
            $score = $latestScores[$facilityId] ?? null;
            if ($score === null || (float)($score['total_score'] ?? 0) <= 0) {
                continue;
            }
            $categoryData = $score['category'] ?? null;
            $category = trim((string)(is_array($categoryData) ? ($categoryData['name'] ?? '') : $categoryData));
            if (isset($counts[$category])) {
                $counts[$category]++;
            }

            $division = trim((string)($facility['division'] ?? 'Unknown Division')) ?: 'Unknown Division';
            $district = trim((string)($facility['Dist_Name'] ?? 'Unknown District')) ?: 'Unknown District';
            foreach ([
                [&$divisionScores, $division, $division],
                [&$districtScores, $division . '|' . $district, $district]
            ] as &$target) {
                [$collection, $key, $name] = $target;
                if (!isset($collection[$key])) {
                    $collection[$key] = [
                        'name' => $name,
                        'division' => $division,
                        'obtained_score' => 0.0,
                        'total_score' => 0.0,
                        'school_count' => 0,
                        'distribution' => ['Abhilasha' => 0, 'Pragati' => 0, 'Jagriti' => 0]
                    ];
                }
                $collection[$key]['obtained_score'] += (float)$score['obtained_score'];
                $collection[$key]['total_score'] += (float)$score['total_score'];
                $collection[$key]['school_count']++;
                if (isset($collection[$key]['distribution'][$category])) {
                    $collection[$key]['distribution'][$category]++;
                }
                $target[0] = $collection;
            }
            unset($target);
        }

        $formatRows = static function (array $rows): array {
            $result = [];
            foreach ($rows as $row) {
                $percentage = $row['total_score'] > 0
                    ? round(($row['obtained_score'] / $row['total_score']) * 100, 2)
                    : 0.0;
                $categoryData = self::configuredCategory('saqshi-education', $percentage);
                $row['percentage'] = $percentage;
                $row['category'] = (string)($categoryData['name'] ?? 'Not Categorised');
                unset($row['obtained_score'], $row['total_score']);
                $result[] = $row;
            }
            usort($result, static fn(array $a, array $b): int => strcasecmp((string)$a['name'], (string)$b['name']));
            return $result;
        };

        return [
            'total_scored' => array_sum($counts),
            'categories' => [
                ['category' => 'Abhilasha', 'count' => $counts['Abhilasha'], 'color' => '#dc2626'],
                ['category' => 'Pragati', 'count' => $counts['Pragati'], 'color' => '#f59e0b'],
                ['category' => 'Jagriti', 'count' => $counts['Jagriti'], 'color' => '#16a34a']
            ],
            'divisions' => $formatRows($divisionScores),
            'districts' => $formatRows($districtScores)
        ];
    }

    private static function latestCompletedFacilityScores(mysqli $con, array $facilityIds = [], bool $includeDomains = false): array
    {
        if (!self::isEducationDomain()) {
            return self::latestCompletedHealthcareFacilityScores($con, $facilityIds, $includeDomains);
        }
        if (!self::tableExists($con, 'assessment_master') || !self::tableExists($con, 'assessment_response') || !self::tableExists($con, 'facility_assessment_round')) return [];
        // One grouped query for every school. Do not call roundModelCategory here:
        // that performs per-school framework/response queries and times out at State scale.
        $rows = self::rows($con, "
            SELECT a.fac_id_fk, a.framework_code, r.checkpoint_id,
                   COALESCE(SUM(r.score), 0) AS obtained_score,
                   COALESCE(SUM(r.max_score), 0) AS total_score
            FROM assessment_master a
            JOIN facility_assessment_round fr ON fr.round_id = a.round_id
            JOIN (
                SELECT am.fac_id_fk, MAX(far.round_no) AS latest_round_no
                FROM assessment_master am
                JOIN facility_assessment_round far ON far.round_id = am.round_id
                WHERE UPPER(am.status) = 'COMPLETED'
                GROUP BY am.fac_id_fk
            ) latest ON latest.fac_id_fk = a.fac_id_fk AND latest.latest_round_no = fr.round_no
            LEFT JOIN assessment_response r ON r.assessment_id = a.assessment_id
            WHERE UPPER(a.status) = 'COMPLETED'
            GROUP BY a.fac_id_fk, a.framework_code, r.checkpoint_id");
        $map = [];
        $checkpointDomains = self::frameworkCheckpointDomains('saqshi-education');
        foreach ($rows as $row) {
            $facilityId = (int)$row['fac_id_fk'];
            $obtained = (float)($row['obtained_score'] ?? 0);
            $possible = (float)($row['total_score'] ?? 0);
            if ($possible <= 0) continue;
            $framework = (string)($row['framework_code'] ?? 'saqshi-education');
            if (!isset($map[$facilityId])) $map[$facilityId] = ['framework_code' => $framework, 'obtained_score' => 0.0, 'total_score' => 0.0, '_domains' => []];
            $map[$facilityId]['obtained_score'] += $obtained;
            $map[$facilityId]['total_score'] += $possible;
            $domain = $checkpointDomains[(int)($row['checkpoint_id'] ?? 0)] ?? null;
            if ($domain !== null) {
                if (!isset($map[$facilityId]['_domains'][$domain])) $map[$facilityId]['_domains'][$domain] = ['obtained_score' => 0.0, 'total_score' => 0.0];
                $map[$facilityId]['_domains'][$domain]['obtained_score'] += $obtained;
                $map[$facilityId]['_domains'][$domain]['total_score'] += $possible;
            }
        }
        foreach ($map as &$score) {
            $score['percentage'] = round(($score['obtained_score'] / $score['total_score']) * 100, 2);
            $score['category'] = self::configuredCategory($score['framework_code'], $score['percentage']);
            $score['models'] = [];
            foreach ($score['_domains'] as $name => $domain) {
                if ($domain['total_score'] <= 0) continue;
                $percentage = round(($domain['obtained_score'] / $domain['total_score']) * 100, 2);
                $score['models'][] = ['model_name' => $name, 'percentage' => $percentage, 'obtained_score' => $domain['obtained_score'], 'total_score' => $domain['total_score'], 'category' => self::configuredCategory($score['framework_code'], $percentage)];
            }
            unset($score['_domains']);
        }
        unset($score);
        return $map;
    }

    /**
     * Returns scores for the latest completed healthcare assessment at each
     * facility, grouped by its configured Area of Concern.
     */
    private static function latestCompletedHealthcareFacilityScores(mysqli $con, array $facilityIds = [], bool $includeDomains = false): array
    {
        if (!self::tableExists($con, 'assessment_master') || !self::tableExists($con, 'assessment_response')) return [];

        $facilityIds = array_values(array_unique(array_filter(array_map('intval', $facilityIds), static fn(int $id): bool => $id > 0)));
        $facilityFilter = $facilityIds ? ' AND a.fac_id_fk IN (' . implode(',', array_fill(0, count($facilityIds), '?')) . ')' : '';
        $facilityTypes = str_repeat('i', count($facilityIds));

        $rows = self::rows($con, "
            SELECT a.fac_id_fk, a.assessment_id, a.framework_code,
                   " . ($includeDomains ? 'r.checkpoint_id,' : '') . "
                   COALESCE(SUM(r.score), 0) AS obtained_score,
                   COALESCE(SUM(r.max_score), 0) AS total_score
            FROM assessment_master a
            INNER JOIN (
                SELECT fac_id_fk, MAX(assessment_id) AS assessment_id
                FROM assessment_master
                WHERE UPPER(status) = 'COMPLETED'
                GROUP BY fac_id_fk
            ) latest ON latest.assessment_id = a.assessment_id
            INNER JOIN assessment_response r ON r.assessment_id = a.assessment_id
            WHERE UPPER(a.status) = 'COMPLETED'
            {$facilityFilter}
            GROUP BY a.fac_id_fk, a.assessment_id, a.framework_code" . ($includeDomains ? ', r.checkpoint_id' : '') . "
        ", $facilityTypes, $facilityIds);

        $map = [];
        foreach ($rows as $row) {
            $facilityId = (int)($row['fac_id_fk'] ?? 0);
            $framework = (string)($row['framework_code'] ?? 'saqshi-nqas');
            $obtained = (float)($row['obtained_score'] ?? 0);
            $possible = (float)($row['total_score'] ?? 0);
            if ($facilityId <= 0 || $possible <= 0) continue;

            if (!isset($map[$facilityId])) {
                $map[$facilityId] = [
                    'framework_code' => $framework,
                    'obtained_score' => 0.0,
                    'total_score' => 0.0,
                    'models' => [],
                    'standards' => [],
                    '_models' => [],
                    '_standards' => []
                ];
            }
            $map[$facilityId]['obtained_score'] += $obtained;
            $map[$facilityId]['total_score'] += $possible;
            if ($includeDomains) {
                $domains = self::frameworkCheckpointDomains($framework);
                $domain = $domains[(int)($row['checkpoint_id'] ?? 0)] ?? '';
                if ($domain !== '') {
                    if (!isset($map[$facilityId]['_models'][$domain])) {
                        $map[$facilityId]['_models'][$domain] = ['model_name' => $domain, 'obtained_score' => 0.0, 'total_score' => 0.0];
                    }
                    $map[$facilityId]['_models'][$domain]['obtained_score'] += $obtained;
                    $map[$facilityId]['_models'][$domain]['total_score'] += $possible;
                }
                $standards = self::frameworkCheckpointStandards($framework);
                $standard = $standards[(int)($row['checkpoint_id'] ?? 0)] ?? '';
                if ($standard !== '') {
                    if (!isset($map[$facilityId]['_standards'][$standard])) {
                        $map[$facilityId]['_standards'][$standard] = ['model_name' => $standard, 'obtained_score' => 0.0, 'total_score' => 0.0];
                    }
                    $map[$facilityId]['_standards'][$standard]['obtained_score'] += $obtained;
                    $map[$facilityId]['_standards'][$standard]['total_score'] += $possible;
                }
            }
        }

        foreach ($map as &$score) {
            $score['percentage'] = $score['total_score'] > 0
                ? round(($score['obtained_score'] / $score['total_score']) * 100, 2)
                : 0.0;
            $score['category'] = self::configuredCategory($score['framework_code'], $score['percentage']);
            if ($includeDomains) {
                $score['models'] = [];
                foreach ($score['_models'] as $model) {
                    if ($model['total_score'] <= 0) continue;
                    $model['percentage'] = round(($model['obtained_score'] / $model['total_score']) * 100, 2);
                    $model['category'] = self::configuredCategory($score['framework_code'], $model['percentage']);
                    $score['models'][] = $model;
                }
                $score['standards'] = [];
                foreach ($score['_standards'] as $standard) {
                    if ($standard['total_score'] <= 0) continue;
                    $standard['percentage'] = round(($standard['obtained_score'] / $standard['total_score']) * 100, 2);
                    $score['standards'][] = $standard;
                }
            }
            unset($score['_models']);
            unset($score['_standards']);
        }
        unset($score);

        return $map;
    }

    private static function frameworkCheckpointDomains(string $frameworkCode): array
    {
        static $cache = [];
        if (isset($cache[$frameworkCode])) return $cache[$frameworkCode];
        $map = [];
        try {
            $engine = FrameworkEngine::load($frameworkCode);
            foreach ($engine->getFacilityTypes() as $type) {
                $typeId = (int)($type['fac_type_id'] ?? 0);
                foreach ($engine->getDepartments($typeId) as $department) {
                    foreach ($engine->getCheckpoints($typeId, (int)($department['fac_dept_id'] ?? 0)) as $checkpoint) {
                        $name = preg_replace('/\s+/', ' ', trim((string)($checkpoint['_concern_name'] ?? '')));
                        if ($name !== '') $map[(int)($checkpoint['csqa_id'] ?? 0)] = $name;
                    }
                }
            }
        } catch (Throwable $e) { return $cache[$frameworkCode] = []; }
        return $cache[$frameworkCode] = $map;
    }

    /** Returns the configured standard reference for each framework checkpoint. */
    private static function frameworkCheckpointStandards(string $frameworkCode): array
    {
        static $cache = [];
        if (isset($cache[$frameworkCode])) return $cache[$frameworkCode];
        $map = [];
        try {
            $path = __DIR__ . '/../config/frameworks/' . basename($frameworkCode) . '.json';
            $data = is_file($path) ? json_decode((string)file_get_contents($path), true) : [];
            $walk = static function (mixed $node, string $standard = '') use (&$walk, &$map): void {
                if (!is_array($node)) return;
                $current = trim((string)($node['c_subtype_Reference_No_fk'] ?? $node['Reference_No'] ?? $standard));
                $checkpointId = (int)($node['csqa_id'] ?? 0);
                if ($checkpointId > 0 && $current !== '') {
                    $map[$checkpointId] = preg_replace('/\s+/', ' ', $current);
                }
                foreach ($node as $value) {
                    if (is_array($value)) $walk($value, $current);
                }
            };
            $walk($data);
        } catch (Throwable $e) { return $cache[$frameworkCode] = []; }
        return $cache[$frameworkCode] = $map;
    }

    /** Add the configured colour/category to a hierarchy aggregate. */
    private static function addHierarchyScore(array &$node, array $score): void
    {
        $node['_score']['obtained'] += (float)$score['obtained_score'];
        $node['_score']['possible'] += (float)$score['total_score'];
        $node['_score']['framework'] = (string)($score['framework_code'] ?? $node['_score']['framework']);
        foreach (($score['models'] ?? []) as $domain) {
            $name = (string)($domain['model_name'] ?? '');
            if ($name === '') continue;
            if (!isset($node['_domains'][$name])) $node['_domains'][$name] = ['obtained_score' => 0.0, 'total_score' => 0.0];
            $node['_domains'][$name]['obtained_score'] += (float)($domain['obtained_score'] ?? 0);
            $node['_domains'][$name]['total_score'] += (float)($domain['total_score'] ?? 0);
        }
    }

    private static function applyHierarchyCategory(array &$node): void
    {
        $score = $node['_score'] ?? [];
        $possible = (float)($score['possible'] ?? 0);
        $percentage = $possible > 0 ? round(((float)$score['obtained'] / $possible) * 100, 2) : null;
        $node['score_percent'] = $percentage;
        $node['category'] = $percentage === null ? null : self::configuredCategory((string)($score['framework'] ?? 'saqshi-education'), $percentage);
        $node['domains'] = [];
        foreach (($node['_domains'] ?? []) as $name => $domain) {
            $total = (float)($domain['total_score'] ?? 0);
            if ($total <= 0) continue;
            $value = round(((float)$domain['obtained_score'] / $total) * 100, 2);
            $node['domains'][] = ['model_name' => $name, 'percentage' => $value, 'obtained_score' => (float)$domain['obtained_score'], 'total_score' => $total, 'category' => self::configuredCategory((string)($score['framework'] ?? 'saqshi-education'), $value)];
        }
        unset($node['_score']);
        unset($node['_domains']);
    }

    private static function configuredCategory(string $frameworkCode, float $percentage): ?array
    {
        $path = __DIR__ . '/../config/scoring/' . basename($frameworkCode) . '.json';
        $policy = is_file($path) ? json_decode((string)file_get_contents($path), true) : [];
        foreach (($policy['performance_levels'] ?? []) as $level) {
            $min = isset($level['min_percent']) ? (float)$level['min_percent'] : null;
            $max = isset($level['max_percent']) ? (float)$level['max_percent'] : null;
            $minOk = $min === null || (($level['min_inclusive'] ?? true) ? $percentage >= $min : $percentage > $min);
            $maxOk = $max === null || (($level['max_inclusive'] ?? true) ? $percentage <= $max : $percentage < $max);
            if ($minOk && $maxOk) return ['name' => $level['name'] ?? '', 'points' => (int)($level['points'] ?? 0)];
        }
        return null;
    }

    /**
     * Handles facility assessment summary processing for this API workflow.
     */
    private static function facilityAssessmentSummary(mysqli $con, int $facilityId): array
    {
        $empty = ['total' => 0, 'active' => 0, 'completed' => 0, 'cancelled' => 0, 'in_progress' => 0, 'other' => 0];
        if (!self::tableExists($con, 'assessment_master')) {
            return $empty;
        }

        $rows = self::rows($con, "
            SELECT UPPER(COALESCE(status, 'UNKNOWN')) AS status, COUNT(*) AS count
            FROM assessment_master
            WHERE fac_id_fk = ? AND status <> 'PENDING'
            GROUP BY UPPER(COALESCE(status, 'UNKNOWN'))
        ", 'i', [$facilityId]);

        foreach ($rows as $row) {
            $status = strtolower(str_replace(' ', '_', (string)($row['status'] ?? 'other')));
            $count = (int)($row['count'] ?? 0);
            $empty['total'] += $count;
            if (isset($empty[$status])) {
                $empty[$status] += $count;
            } else {
                $empty['other'] += $count;
            }
        }

        return $empty;
    }

    /**
     * Handles facility performance summary processing for this API workflow.
     */
    private static function facilityPerformanceSummary(mysqli $con, int $facilityId): array
    {
        $empty = ['kpi_entries' => 0, 'outcome_entries' => 0, 'months' => 0, 'latest_period' => null];
        if (!self::tableExists($con, 'performance_entries')) {
            return $empty;
        }

        $row = self::one($con, "
            SELECT
                SUM(CASE WHEN indicator_type = 'KPI' THEN 1 ELSE 0 END) AS kpi_entries,
                SUM(CASE WHEN indicator_type = 'OUTCOME' THEN 1 ELSE 0 END) AS outcome_entries,
                COUNT(DISTINCT CONCAT(entry_year, '-', LPAD(entry_month, 2, '0'))) AS months,
                MAX(CONCAT(entry_year, '-', LPAD(entry_month, 2, '0'))) AS latest_period
            FROM performance_entries
            WHERE fac_id = ?
        ", 'i', [$facilityId]);

        return [
            'kpi_entries' => (int)($row['kpi_entries'] ?? 0),
            'outcome_entries' => (int)($row['outcome_entries'] ?? 0),
            'months' => (int)($row['months'] ?? 0),
            'latest_period' => $row['latest_period'] ?? null
        ];
    }

    /**
     * Handles facility cqi summary processing for this API workflow.
     */
    private static function facilityCqiSummary(mysqli $con, int $facilityId): array
    {
        $empty = ['total_action_plans' => 0, 'completed' => 0, 'pending' => 0, 'overdue' => 0, 'open_gaps' => 0];
        if (!self::tableExists($con, 'assessment_action_plan') || !self::tableExists($con, 'assessment_master')) {
            return $empty;
        }

        $row = self::one($con, "
            SELECT
                COUNT(*) AS total_action_plans,
                SUM(CASE WHEN UPPER(COALESCE(ap.status, '')) IN ('COMPLETED','CLOSED') THEN 1 ELSE 0 END) AS completed,
                SUM(CASE WHEN UPPER(COALESCE(ap.status, '')) NOT IN ('COMPLETED','CLOSED') THEN 1 ELSE 0 END) AS pending,
                SUM(CASE WHEN ap.target_date IS NOT NULL AND ap.target_date < CURDATE() AND UPPER(COALESCE(ap.status, '')) NOT IN ('COMPLETED','CLOSED') THEN 1 ELSE 0 END) AS overdue
            FROM assessment_action_plan ap
            INNER JOIN assessment_master a ON a.assessment_id = ap.assessment_id
            WHERE a.fac_id_fk = ?
        ", 'i', [$facilityId]);

        return [
            'total_action_plans' => (int)($row['total_action_plans'] ?? 0),
            'completed' => (int)($row['completed'] ?? 0),
            'pending' => (int)($row['pending'] ?? 0),
            'overdue' => (int)($row['overdue'] ?? 0),
            'open_gaps' => (int)($row['pending'] ?? 0)
        ];
    }

    /**
     * Handles resolve facility id processing for this API workflow.
     */
    public static function resolveFacilityId(mysqli $con, string $search): int
    {
        $search = trim($search);
        if ($search === '') {
            return 0;
        }

        if (ctype_digit($search)) {
            $id = (int)$search;
            if (isset(self::facilitiesById()[$id])) {
                return $id;
            }
        }

        $matches = self::filteredFacilities(['search' => $search]);
        if ($matches) {
            return (int)($matches[0]['fac_id'] ?? 0);
        }

        if (!self::tableExists($con, 'facilities')) {
            return 0;
        }

        $like = '%' . $search . '%';
        return (int)self::scalar($con, "
            SELECT fac_id
            FROM facilities
            WHERE fac_name LIKE ?
               OR CAST(NIN_no AS CHAR) LIKE ?
               OR CAST(fac_id AS CHAR) LIKE ?
            ORDER BY fac_name
            LIMIT 1
        ", 'sss', [$like, $like, $like]);
    }

    /**
     * Handles users processing for this API workflow.
     */
    public static function users(mysqli $con, array $filters = []): array
    {
        if (!self::tableExists($con, 's_user')) {
            return ['summary' => ['active' => 0, 'inactive' => 0], 'pagination' => ['page' => 1, 'per_page' => 50, 'total_rows' => 0, 'total_pages' => 1], 'rows' => []];
        }

        $pagination = self::pagination($filters);
        $page = $pagination['page'];
        $perPage = $pagination['per_page'];
        $offset = $pagination['offset'];
        $where = ['1=1'];
        $types = '';
        $params = [];

        // Role 11 is a restricted management account. It may administer
        // Facility User accounts plus administrator and Mentor/Assessor accounts,
        // without receiving the full state-user list.
        if (!empty($filters['management_roles_only'])) {
            $where[] = "(u.role_id_fk = 1 OR LOWER(COALESCE(r.role_name, '')) LIKE '%admin%' OR LOWER(COALESCE(r.role_name, '')) LIKE '%assessor%' OR LOWER(COALESCE(r.role_name, '')) LIKE '%mentor%')";
        }

        if (!empty($filters['role_id'])) {
            $where[] = 'u.role_id_fk = ?';
            $types .= 'i';
            $params[] = (int)$filters['role_id'];
        }

        $search = trim((string)($filters['search'] ?? ''));
        if ($search !== '') {
            $where[] = "(u.u_name LIKE ? OR CAST(u.u_id AS CHAR) LIKE ? OR r.role_name LIKE ? OR f.fac_name LIKE ? OR f.Dist_Name LIKE ? OR CAST(f.NIN_no AS CHAR) LIKE ?)";
            $like = '%' . $search . '%';
            $types .= 'ssssss';
            array_push($params, $like, $like, $like, $like, $like, $like);
        }

        // Overview cards intentionally remain stable while the directory tabs
        // filter its rows, so an administrator always sees the full access picture.
        $summaryWhere = 'WHERE ' . implode(' AND ', $where);
        $status = strtolower(trim((string)($filters['status'] ?? '')));
        if ($status === 'active') {
            $where[] = 'u.is_active = 1';
        } elseif ($status === 'inactive') {
            $where[] = 'u.is_active <> 1';
        }

        $sqlWhere = 'WHERE ' . implode(' AND ', $where);
        $summary = self::one($con, "
            SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN u.is_active = 1 THEN 1 ELSE 0 END) AS active,
                SUM(CASE WHEN u.is_active <> 1 THEN 1 ELSE 0 END) AS inactive,
                SUM(CASE WHEN u.fac_id_fk IS NOT NULL AND u.fac_id_fk > 0 THEN 1 ELSE 0 END) AS facility_linked,
                SUM(CASE WHEN u.fac_id_fk IS NULL OR u.fac_id_fk = 0 THEN 1 ELSE 0 END) AS unassigned
            FROM s_user u
            LEFT JOIN u_role r ON r.role_id = u.role_id_fk
            LEFT JOIN facilities f ON f.fac_id = u.fac_id_fk
            {$summaryWhere}
        ", $types, $params);
        $total = self::one($con, "
            SELECT COUNT(*) AS row_count
            FROM s_user u
            LEFT JOIN u_role r ON r.role_id = u.role_id_fk
            LEFT JOIN facilities f ON f.fac_id = u.fac_id_fk
            {$sqlWhere}
        ", $types, $params);
        $rows = self::rows($con, "
            SELECT u.u_id, u.u_name, u.f_name, u.m_name, u.l_name, u.mail_id, u.mob_no,
                   u.role_id_fk, r.role_name, u.is_active, u.fac_id_fk, f.fac_name, f.Dist_Name AS district
            FROM s_user u
            LEFT JOIN u_role r ON r.role_id = u.role_id_fk
            LEFT JOIN facilities f ON f.fac_id = u.fac_id_fk
            {$sqlWhere}
            ORDER BY u.u_id DESC
            LIMIT ? OFFSET ?
        ", $types . 'ii', array_merge($params, [$perPage, $offset]));

        foreach ($rows as &$row) {
            $row = Crypto::decryptFields($row, ['f_name', 'm_name', 'l_name', 'mail_id', 'mob_no']);
            $nameParts = array_values(array_filter([
                (string)($row['f_name'] ?? ''),
                (string)($row['m_name'] ?? ''),
                (string)($row['l_name'] ?? '')
            ], static fn(string $value): bool => $value !== ''));
            // Legacy/test records may contain invalid profile text. Do not
            // promote it as a display name; the UI will fall back to u_name.
            $row['full_name'] = $nameParts && array_reduce(
                $nameParts,
                static fn(bool $valid, string $value): bool => $valid && Security::isValidPersonName($value),
                true
            ) ? implode(' ', $nameParts) : '';
        }
        unset($row);

        return [
            'summary' => $summary,
            'pagination' => self::paginationMeta($pagination, (int)($total['row_count'] ?? 0)),
            'rows' => $rows
        ];
    }

    /**
     * Handles update user status processing for this API workflow.
     */
    public static function updateUserStatus(mysqli $con, int $userId, int $isActive): array
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException('User ID is required.');
        }

        if (!self::tableExists($con, 's_user')) {
            throw new RuntimeException('User table is not available.');
        }

        $row = self::one($con, "SELECT u_id, u_name, is_active FROM s_user WHERE u_id = ? LIMIT 1", 'i', [$userId]);
        if (!$row) {
            throw new InvalidArgumentException('User not found.');
        }

        $status = $isActive === 1 ? 1 : 0;
        $stmt = $con->prepare("UPDATE s_user SET is_active = ? WHERE u_id = ?");
        if (!$stmt) {
            throw new RuntimeException('User status update prepare failed.');
        }

        $stmt->bind_param('ii', $status, $userId);
        $stmt->execute();

        Event::dispatch('state.user.status_updated', [
            'target_user_id' => $userId,
            'is_active' => $status,
            'action_by' => SessionManager::userId()
        ]);

        return [
            'u_id' => $userId,
            'u_name' => (string)($row['u_name'] ?? ''),
            'is_active' => $status
        ];
    }

    /**
     * Handles attention processing for this API workflow.
     */
    public static function attention(mysqli $con, array $filters = []): array
    {
        $items = [];
        $cqi = self::cqiSummary($con, $filters);
        if (($cqi['overdue'] ?? 0) > 0) {
            $items[] = ['type' => 'CQI', 'label' => 'Overdue action plans', 'count' => (int)$cqi['overdue']];
        }
        $assessment = self::assessmentProgress($con, $filters, true);
        if (($assessment['active'] ?? 0) > 0) {
            $items[] = ['type' => 'Assessment', 'label' => 'Active assessments', 'count' => (int)$assessment['active']];
        }
        return $items;
    }

    /**
     * Handles current month status processing for this API workflow.
     */
    public static function currentMonthStatus(mysqli $con, array $filters = []): array
    {
        $month = (int)($filters['month'] ?? date('n'));
        $year = (int)($filters['year'] ?? date('Y'));
        if ($month < 1 || $month > 12) {
            $month = (int)date('n');
        }
        if ($year < 2000) {
            $year = (int)date('Y');
        }

        $assessment = [
            'started' => 0,
            'in_progress' => 0,
            'completed' => 0,
            'facilities_started' => 0,
            'facilities_completed' => 0,
            'period' => sprintf('%04d-%02d', $year, $month)
        ];

        if (self::tableExists($con, 'assessment_master')) {
            $where = self::assessmentWhere($con, $filters);
            $startedColumn = self::columnExists($con, 'assessment_master', 'start_date') ? 'start_date' : null;
            $completedColumn = self::columnExists($con, 'assessment_master', 'completed_on') ? 'completed_on' : null;

            if ($startedColumn !== null) {
                $assessment['started'] = (int)self::scalar($con, "
                    SELECT COUNT(*)
                    FROM assessment_master a
                    {$where['sql']}
                      AND MONTH(a.{$startedColumn}) = ?
                      AND YEAR(a.{$startedColumn}) = ?
                ", $where['types'] . 'ii', array_merge($where['params'], [$month, $year]));

                $assessment['facilities_started'] = (int)self::scalar($con, "
                    SELECT COUNT(DISTINCT a.fac_id_fk)
                    FROM assessment_master a
                    {$where['sql']}
                      AND MONTH(a.{$startedColumn}) = ?
                      AND YEAR(a.{$startedColumn}) = ?
                ", $where['types'] . 'ii', array_merge($where['params'], [$month, $year]));

                $assessment['in_progress'] = (int)self::scalar($con, "
                    SELECT COUNT(*)
                    FROM assessment_master a
                    {$where['sql']}
                      AND UPPER(COALESCE(a.status, '')) IN ('ACTIVE','IN_PROGRESS')
                      AND MONTH(a.{$startedColumn}) = ?
                      AND YEAR(a.{$startedColumn}) = ?
                ", $where['types'] . 'ii', array_merge($where['params'], [$month, $year]));
            }

            if ($completedColumn !== null) {
                $assessment['completed'] = (int)self::scalar($con, "
                    SELECT COUNT(*)
                    FROM assessment_master a
                    {$where['sql']}
                      AND UPPER(COALESCE(a.status, '')) = 'COMPLETED'
                      AND MONTH(a.{$completedColumn}) = ?
                      AND YEAR(a.{$completedColumn}) = ?
                ", $where['types'] . 'ii', array_merge($where['params'], [$month, $year]));

                $assessment['facilities_completed'] = (int)self::scalar($con, "
                    SELECT COUNT(DISTINCT a.fac_id_fk)
                    FROM assessment_master a
                    {$where['sql']}
                      AND UPPER(COALESCE(a.status, '')) = 'COMPLETED'
                      AND MONTH(a.{$completedColumn}) = ?
                      AND YEAR(a.{$completedColumn}) = ?
                ", $where['types'] . 'ii', array_merge($where['params'], [$month, $year]));
            } elseif (self::columnExists($con, 'assessment_master', 'end_date')) {
                $assessment['completed'] = (int)self::scalar($con, "
                    SELECT COUNT(*)
                    FROM assessment_master a
                    {$where['sql']}
                      AND UPPER(COALESCE(a.status, '')) = 'COMPLETED'
                      AND MONTH(a.end_date) = ?
                      AND YEAR(a.end_date) = ?
                ", $where['types'] . 'ii', array_merge($where['params'], [$month, $year]));

                $assessment['facilities_completed'] = (int)self::scalar($con, "
                    SELECT COUNT(DISTINCT a.fac_id_fk)
                    FROM assessment_master a
                    {$where['sql']}
                      AND UPPER(COALESCE(a.status, '')) = 'COMPLETED'
                      AND MONTH(a.end_date) = ?
                      AND YEAR(a.end_date) = ?
                ", $where['types'] . 'ii', array_merge($where['params'], [$month, $year]));
            }
        }

        $performance = [
            'kpi_filled' => 0,
            'outcome_filled' => 0,
            'performance_entries' => 0,
            'period' => sprintf('%04d-%02d', $year, $month)
        ];

        $actionPlans = [
            'updated' => 0,
            'completed' => 0,
            'facilities' => 0,
            'facilities_completed' => 0,
            'period' => sprintf('%04d-%02d', $year, $month)
        ];

        $facilityMasterTable = self::tableExists($con, 'facilities')
            ? 'facilities'
            : (self::tableExists($con, 'fac_master') ? 'fac_master' : '');

        if (self::tableExists($con, 'performance_entries') && $facilityMasterTable !== '') {
            $where = self::facilityWhere($con, $filters);
            $where['sql'] .= ' AND pe.entry_month = ? AND pe.entry_year = ?';
            $where['types'] .= 'ii';
            $where['params'][] = $month;
            $where['params'][] = $year;

            $row = self::one($con, "
                SELECT
                    COUNT(DISTINCT CASE WHEN pe.indicator_type = 'KPI' THEN pe.fac_id END) AS kpi_filled,
                    COUNT(DISTINCT CASE WHEN pe.indicator_type = 'OUTCOME' THEN pe.fac_id END) AS outcome_filled,
                    COUNT(*) AS performance_entries
                FROM performance_entries pe
                LEFT JOIN {$facilityMasterTable} f ON f.fac_id = pe.fac_id
                {$where['sql']}
            ", $where['types'], $where['params']);

            $performance['kpi_filled'] = (int)($row['kpi_filled'] ?? 0);
            $performance['outcome_filled'] = (int)($row['outcome_filled'] ?? 0);
            $performance['performance_entries'] = (int)($row['performance_entries'] ?? 0);
        }

        if (self::tableExists($con, 'assessment_action_plan')
            && self::tableExists($con, 'assessment_master')
            && $facilityMasterTable !== ''
            && self::columnExists($con, 'assessment_action_plan', 'updated_on')) {
            $where = self::facilityWhere($con, $filters);
            $completedDateExpression = self::columnExists($con, 'assessment_action_plan', 'closed_on')
                ? 'COALESCE(ap.closed_on, ap.updated_on)'
                : 'ap.updated_on';
            $row = self::one($con, "
                SELECT
                    COUNT(*) AS updated,
                    SUM(CASE WHEN UPPER(COALESCE(ap.status, '')) IN ('COMPLETED', 'CLOSED') THEN 1 ELSE 0 END) AS completed,
                    COUNT(DISTINCT a.fac_id_fk) AS facilities,
                    COUNT(DISTINCT CASE
                        WHEN UPPER(COALESCE(ap.status, '')) IN ('COMPLETED', 'CLOSED')
                         AND MONTH({$completedDateExpression}) = ?
                         AND YEAR({$completedDateExpression}) = ?
                        THEN a.fac_id_fk
                    END) AS facilities_completed
                FROM assessment_action_plan ap
                INNER JOIN assessment_master a ON a.assessment_id = ap.assessment_id
                INNER JOIN {$facilityMasterTable} f ON f.fac_id = a.fac_id_fk
                {$where['sql']}
                  AND MONTH(ap.updated_on) = ?
                  AND YEAR(ap.updated_on) = ?
            ", 'ii' . $where['types'] . 'ii', array_merge([$month, $year], $where['params'], [$month, $year]));
            $actionPlans['updated'] = (int)($row['updated'] ?? 0);
            $actionPlans['completed'] = (int)($row['completed'] ?? 0);
            $actionPlans['facilities'] = (int)($row['facilities'] ?? 0);
            $actionPlans['facilities_completed'] = (int)($row['facilities_completed'] ?? 0);
        }

        return [
            'month' => $month,
            'year' => $year,
            'period' => sprintf('%04d-%02d', $year, $month),
            'assessment' => $assessment,
            'performance' => $performance,
            'action_plans' => $actionPlans
        ];
    }

    /**
     * Handles latest assessment attention processing for this API workflow.
     */
    public static function latestAssessmentAttention(mysqli $con, array $filters = []): array
    {
        $empty = [
            'summary' => [
                'latest_assessment_facilities' => 0,
                'low_score_facilities' => 0,
                'threshold_percent' => 50,
                'lowest_score_percent' => 0,
                'average_score_percent' => 0
            ],
            'rows' => []
        ];

        if (!self::tableExists($con, 'assessment_master') || !self::tableExists($con, 'facilities')) {
            return $empty;
        }

        $responseTable = self::tableExists($con, 'assessment_response')
            ? 'assessment_response'
            : (self::tableExists($con, 'assessment_cycle_response') ? 'assessment_cycle_response' : '');
        if ($responseTable === '') {
            return $empty;
        }

        $assessmentColumn = self::columnExists($con, $responseTable, 'assessment_id') ? 'assessment_id' : 'cycle_id';
        $where = self::facilityWhere($con, $filters);
        $actionJoin = '';
        $scoreExpression = 'r.score';
        if (self::tableExists($con, 'assessment_action_plan')) {
            $actionJoin = "
                LEFT JOIN assessment_action_plan ap
                  ON ap.assessment_id = r.{$assessmentColumn}
                 AND ap.dept_id = r.dept_id
                 AND ap.checkpoint_id = r.checkpoint_id
            ";
            $scoreExpression = 'COALESCE(ap.revised_score, r.score)';
        }

        $scoreSql = "
            CASE
                WHEN COALESCE(response_totals.checkpoint_done, 0) > 0
                THEN ROUND((COALESCE(response_totals.obtained_score, 0) / (response_totals.checkpoint_done * 2)) * 100, 2)
                ELSE 0
            END
        ";

        $baseSql = "
            FROM assessment_master a
            INNER JOIN (
                SELECT fac_id_fk, MAX(assessment_id) AS assessment_id
                FROM assessment_master
                WHERE fac_id_fk IS NOT NULL
                GROUP BY fac_id_fk
            ) latest ON latest.assessment_id = a.assessment_id
            LEFT JOIN facilities f ON f.fac_id = a.fac_id_fk
            LEFT JOIN (
                SELECT r.{$assessmentColumn} AS assessment_id,
                       COUNT(DISTINCT r.checkpoint_id) AS checkpoint_done,
                       COALESCE(SUM({$scoreExpression}), 0) AS obtained_score
                FROM {$responseTable} r
                {$actionJoin}
                GROUP BY r.{$assessmentColumn}
            ) response_totals ON response_totals.assessment_id = a.assessment_id
            {$where['sql']}
        ";

        $summary = self::one($con, "
            SELECT
                COUNT(*) AS latest_assessment_facilities,
                SUM(CASE WHEN score_percent < 50 THEN 1 ELSE 0 END) AS low_score_facilities,
                MIN(score_percent) AS lowest_score_percent,
                ROUND(AVG(score_percent), 2) AS average_score_percent
            FROM (
                SELECT {$scoreSql} AS score_percent
                {$baseSql}
            ) latest_scores
        ", $where['types'], $where['params']);

        $rows = self::rows($con, "
            SELECT *
            FROM (
                SELECT
                    a.fac_id_fk,
                    COALESCE(f.fac_name, 'Unnamed Facility') AS fac_name,
                    COALESCE(f.Dist_Name, '') AS district,
                    COALESCE(f.Block_Name, '') AS block,
                    COALESCE(CAST(f.NIN_no AS CHAR), '') AS nin_no,
                    a.assessment_id,
                    a.assessment_name,
                    a.status,
                    COALESCE(response_totals.checkpoint_done, 0) AS checkpoint_done,
                    {$scoreSql} AS score_percent
                {$baseSql}
            ) latest_scores
            WHERE score_percent < 50
            ORDER BY score_percent ASC, checkpoint_done ASC, assessment_id DESC
            LIMIT 10
        ", $where['types'], $where['params']);

        return [
            'summary' => [
                'latest_assessment_facilities' => (int)($summary['latest_assessment_facilities'] ?? 0),
                'low_score_facilities' => (int)($summary['low_score_facilities'] ?? 0),
                'threshold_percent' => 50,
                'lowest_score_percent' => round((float)($summary['lowest_score_percent'] ?? 0), 2),
                'average_score_percent' => round((float)($summary['average_score_percent'] ?? 0), 2)
            ],
            'rows' => $rows
        ];
    }

    /**
     * Handles normalize filters processing for this API workflow.
     */
    private static function normalizeFilters(array $filters): array
    {
        return [
            'state_code' => (string)($filters['state_code'] ?? ''),
            'division' => (string)($filters['division'] ?? ''),
            'district' => (string)($filters['district'] ?? ''),
            'block' => (string)($filters['block'] ?? ''),
            'facility_type' => (string)($filters['facility_type'] ?? ''),
            'search' => trim((string)($filters['search'] ?? '')),
            'month' => (string)($filters['month'] ?? ''),
            'year' => (string)($filters['year'] ?? '')
        ];
    }

    /**
     * Handles pagination processing for this API workflow.
     */
    private static function pagination(array $filters, int $defaultPerPage = 50, int $maxPerPage = 100): array
    {
        $page = max(1, (int)($filters['page'] ?? 1));
        $perPage = min($maxPerPage, max(10, (int)($filters['per_page'] ?? $defaultPerPage)));

        return [
            'page' => $page,
            'per_page' => $perPage,
            'offset' => ($page - 1) * $perPage
        ];
    }

    /**
     * Handles pagination meta processing for this API workflow.
     */
    private static function paginationMeta(array $pagination, int $totalRows): array
    {
        return [
            'page' => (int)$pagination['page'],
            'per_page' => (int)$pagination['per_page'],
            'total_rows' => $totalRows,
            'total_pages' => max(1, (int)ceil($totalRows / max(1, (int)$pagination['per_page'])))
        ];
    }

    /**
     * Handles facilities from json processing for this API workflow.
     */
    private static function facilitiesFromJson(): array
    {
        static $facilities = null;
        static $sourceVersion = null;

        $path = __DIR__ . '/../config/masters/facilities.json';
        $currentVersion = is_file($path) ? ((string)filemtime($path) . ':' . (string)filesize($path)) : 'missing';

        // Long-running PHP/IIS workers may retain static values. Reload the
        // authoritative master immediately when its file changes.
        if ($facilities !== null && $sourceVersion === $currentVersion) {
            return $facilities;
        }

        $sourceVersion = $currentVersion;

        if (!is_file($path)) {
            $facilities = [];
            return $facilities;
        }

        $data = json_decode((string)file_get_contents($path), true);

        if (!is_array($data)) {
            $facilities = [];
            return $facilities;
        }

        $rows = [];

        foreach ($data as $state) {
            foreach (($state['divisions'] ?? []) as $division) {
                foreach (($division['districts'] ?? []) as $district) {
                    foreach (($district['blocks'] ?? []) as $block) {
                        foreach (($block['facilities'] ?? []) as $facility) {
                            if (!is_array($facility)) {
                                continue;
                            }

                            $facility['state_id'] = $facility['state_id'] ?? $state['state_id'] ?? null;
                            $facility['state_code'] = $facility['state_code'] ?? $state['state_code'] ?? $state['state_id'] ?? null;
                            $facility['state_name'] = $facility['state_name'] ?? $state['state_name'] ?? '';
                            $facility['division_id'] = $facility['division_id'] ?? $division['division_id'] ?? null;
                            $facility['division'] = $facility['division'] ?? $division['division_name'] ?? $division['division'] ?? '';
                            $facility['dist_id'] = $facility['dist_id'] ?? $district['dist_id'] ?? null;
                            $facility['Dist_Name'] = $facility['Dist_Name'] ?? $district['dist_name'] ?? $district['Dist_Name'] ?? '';
                            $facility['block_id'] = $facility['block_id'] ?? $block['block_id'] ?? null;
                            $facility['Block_Name'] = $facility['Block_Name'] ?? $block['block_name'] ?? $block['Block_Name'] ?? '';
                            $facility['NIN_no'] = $facility['NIN_no'] ?? $facility['nin_no'] ?? null;
                            $facility['Health_facilty_type'] = $facility['Health_facilty_type'] ?? $facility['fac_type_id'] ?? null;

                            $rows[] = $facility;
                        }
                    }
                }
            }
        }

        $facilities = $rows;
        return $facilities;
    }

    /**
     * Handles filtered facilities processing for this API workflow.
     */
    private static function filteredFacilities(array $filters): array
    {
        $facilities = self::facilitiesFromJson();

        return array_values(array_filter($facilities, function (array $facility) use ($filters): bool {
            if (($filters['state_code'] ?? '') !== '') {
                $stateNeedle = (string)$filters['state_code'];
                if (
                    (string)($facility['state_code'] ?? '') !== $stateNeedle &&
                    (string)($facility['state_id'] ?? '') !== $stateNeedle &&
                    strcasecmp((string)($facility['state_name'] ?? ''), $stateNeedle) !== 0
                ) {
                    return false;
                }
            }

            foreach ([
                'division' => 'division',
                'district' => 'Dist_Name',
                'block' => 'Block_Name'
            ] as $filterKey => $facilityKey) {
                if (($filters[$filterKey] ?? '') !== '' && strcasecmp((string)($facility[$facilityKey] ?? ''), (string)$filters[$filterKey]) !== 0) {
                    return false;
                }
            }

            if (($filters['facility_type'] ?? '') !== '') {
                $needle = (string)$filters['facility_type'];
                if (
                    (string)($facility['Health_facilty_type'] ?? '') !== $needle &&
                    (string)($facility['fac_type_id'] ?? '') !== $needle &&
                    strcasecmp((string)($facility['facilities_type'] ?? ''), $needle) !== 0
                ) {
                    return false;
                }
            }

            $search = strtolower(trim((string)($filters['search'] ?? '')));
            if ($search !== '') {
                $haystack = strtolower(implode(' ', [
                    $facility['fac_name'] ?? '',
                    $facility['NIN_no'] ?? '',
                    $facility['nin_no'] ?? '',
                    $facility['fac_id'] ?? '',
                    $facility['Dist_Name'] ?? '',
                    $facility['Block_Name'] ?? ''
                ]));

                if (!str_contains($haystack, $search)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * Handles facilities by id processing for this API workflow.
     */
    private static function facilitiesById(): array
    {
        $indexed = [];

        foreach (self::facilitiesFromJson() as $facility) {
            $id = (int)($facility['fac_id'] ?? 0);

            if ($id > 0) {
                $indexed[$id] = $facility;
            }
        }

        return $indexed;
    }

    /**
     * Handles facility coordinates from db processing for this API workflow.
     */
    private static function facilityCoordinatesFromDb(mysqli $con, array $filters = []): array
    {
        $indexed = ['id' => [], 'nin' => []];

        if (!self::tableExists($con, 'facilities')) {
            return $indexed;
        }

        $where = self::facilityWhere($con, $filters);
        $rows = self::rows($con, "
            SELECT
                fac_id,
                NIN_no,
                fac_name,
                Dist_Name AS district,
                Block_Name AS block,
                Health_facilty_type AS facility_type,
                lat,
                longit
            FROM facilities f
            {$where['sql']}
              AND lat IS NOT NULL
              AND longit IS NOT NULL
        ", $where['types'], $where['params']);

        foreach ($rows as $row) {
            $facId = (int)($row['fac_id'] ?? 0);
            $nin = self::normalizeNin($row['NIN_no'] ?? '');

            if ($facId > 0) {
                $indexed['id'][$facId] = $row;
            }
            if ($nin !== '') {
                $indexed['nin'][$nin] = $row;
            }
        }

        return $indexed;
    }

    /**
     * Handles map boundary processing for this API workflow.
     */
    public static function mapBoundary(mixed $state): array
    {
        $config = self::mapMasterConfig();
        $selected = self::selectedMapState(['state_code' => $state], $config);
        $source = (string)($selected['source'] ?? '');

        if ($source === '') {
            throw new InvalidArgumentException('Map boundary source is not configured.');
        }

        $path = self::mapSourcePath($source);
        if (!$path || !is_file($path)) {
            throw new InvalidArgumentException('Configured map boundary file was not found.');
        }

        $data = json_decode((string)file_get_contents($path), true);
        if (!is_array($data)) {
            throw new InvalidArgumentException('Configured map boundary file is not valid JSON.');
        }

        if (($data['type'] ?? '') === 'FeatureCollection') {
            return $data;
        }

        if (($data['type'] ?? '') === 'Topology') {
            return self::topologyToFeatureCollection($data);
        }

        throw new InvalidArgumentException('Map boundary JSON must be GeoJSON FeatureCollection or Topology.');
    }

    /**
     * Handles map config processing for this API workflow.
     */
    private static function mapConfig(array $filters = []): array
    {
        $config = self::mapMasterConfig();
        $settings = is_array($config['settings'] ?? null) ? $config['settings'] : [];
        $selected = self::selectedMapState($filters, $config);
        $stateKey = (string)($selected['_key'] ?? ($config['default_state'] ?? ''));

        return [
            'state_key' => $stateKey,
            'state_label' => $selected['label'] ?? $stateKey,
            'center' => $selected['center'] ?? $settings['center'] ?? [26.8467, 80.9462],
            'zoom' => (int)($selected['zoom'] ?? $settings['zoom'] ?? 7),
            'min_zoom' => (int)($settings['min_zoom'] ?? 5),
            'max_zoom' => (int)($settings['max_zoom'] ?? 18),
            'tile_url' => $settings['tile_url'] ?? 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
            'attribution' => $settings['attribution'] ?? '&copy; OpenStreetMap contributors',
            'boundary_url' => '/api/state/v1/boundary.php?state=' . rawurlencode($stateKey),
            'boundary_source_url' => $selected['source'] ?? null,
            'boundary_type' => $selected['source_type'] ?? null
        ];
    }

    private static function isEducationDomain(): bool
    {
        $path = __DIR__ . '/../config/domain.json';
        $config = is_file($path) ? json_decode((string)file_get_contents($path), true) : [];
        return strtolower(trim((string)($config['domain'] ?? ''))) === 'education';
    }

    /**
     * Handles map master config processing for this API workflow.
     */
    private static function mapMasterConfig(): array
    {
        $path = __DIR__ . '/../config/masters/map_config.json';
        $data = is_file($path) ? json_decode((string)file_get_contents($path), true) : [];
        return is_array($data) ? $data : [];
    }

    /**
     * Handles selected map state processing for this API workflow.
     */
    private static function selectedMapState(array $filters, array $config): array
    {
        $states = is_array($config['states'] ?? null) ? $config['states'] : [];
        $needles = array_filter(array_map(
            fn($value) => self::mapKey((string)$value),
            [
                $filters['state'] ?? '',
                $filters['state_code'] ?? '',
                $filters['state_id'] ?? '',
                $filters['state_name'] ?? ''
            ]
        ));

        foreach ($states as $key => $state) {
            $aliases = array_merge([$key, $state['label'] ?? ''], $state['aliases'] ?? []);
            $normalizedAliases = array_map(fn($alias) => self::mapKey((string)$alias), $aliases);

            foreach ($needles as $needle) {
                if (in_array($needle, $normalizedAliases, true)) {
                    $state['_key'] = (string)$key;
                    return $state;
                }
            }
        }

        $default = (string)($config['default_state'] ?? array_key_first($states));
        $state = $states[$default] ?? reset($states) ?: [];
        $state['_key'] = $default !== '' ? $default : (string)array_key_first($states);
        return $state;
    }

    /**
     * Handles map key processing for this API workflow.
     */
    private static function mapKey(string $value): string
    {
        return preg_replace('/[^A-Z0-9]+/', '_', strtoupper(trim($value))) ?? '';
    }

    /**
     * Handles map source path processing for this API workflow.
     */
    private static function mapSourcePath(string $source): ?string
    {
        $root = dirname(__DIR__, 2);
        $relative = ltrim(str_replace(['\\', '..'], ['/', ''], $source), '/');
        $path = $root . '/' . $relative;
        $real = realpath($path);
        $allowed = [
            realpath($root . '/api/config/masters'),
            realpath($root . '/assets/map')
        ];

        foreach ($allowed as $base) {
            if ($real && $base && str_starts_with($real, $base)) {
                return $real;
            }
        }

        return null;
    }

    /**
     * Handles topology to feature collection processing for this API workflow.
     */
    private static function topologyToFeatureCollection(array $topology): array
    {
        $features = [];
        $objects = is_array($topology['objects'] ?? null) ? $topology['objects'] : [];

        foreach ($objects as $object) {
            foreach (self::topologyGeometries($object) as $geometry) {
                $converted = self::topologyGeometry($geometry, $topology);
                if ($converted) {
                    $features[] = [
                        'type' => 'Feature',
                        'properties' => is_array($geometry['properties'] ?? null) ? $geometry['properties'] : [],
                        'geometry' => $converted
                    ];
                }
            }
        }

        return [
            'type' => 'FeatureCollection',
            'features' => $features
        ];
    }

    /**
     * Handles topology geometries processing for this API workflow.
     */
    private static function topologyGeometries(array $object): array
    {
        if (($object['type'] ?? '') === 'GeometryCollection') {
            return is_array($object['geometries'] ?? null) ? $object['geometries'] : [];
        }

        return [$object];
    }

    /**
     * Handles topology geometry processing for this API workflow.
     */
    private static function topologyGeometry(array $geometry, array $topology): ?array
    {
        $type = $geometry['type'] ?? '';
        $arcs = $geometry['arcs'] ?? [];

        if ($type === 'Polygon') {
            return [
                'type' => 'Polygon',
                'coordinates' => array_map(fn($ring) => self::topologyLine($ring, $topology), $arcs)
            ];
        }

        if ($type === 'MultiPolygon') {
            return [
                'type' => 'MultiPolygon',
                'coordinates' => array_map(
                    fn($polygon) => array_map(fn($ring) => self::topologyLine($ring, $topology), $polygon),
                    $arcs
                )
            ];
        }

        return null;
    }

    /**
     * Handles topology line processing for this API workflow.
     */
    private static function topologyLine(array $arcRefs, array $topology): array
    {
        $line = [];

        foreach ($arcRefs as $position => $arcRef) {
            $arc = self::topologyArc((int)$arcRef, $topology);
            if ($position > 0 && $arc) {
                array_shift($arc);
            }
            $line = array_merge($line, $arc);
        }

        return $line;
    }

    /**
     * Handles topology arc processing for this API workflow.
     */
    private static function topologyArc(int $arcRef, array $topology): array
    {
        $index = $arcRef < 0 ? ~$arcRef : $arcRef;
        $rawArc = $topology['arcs'][$index] ?? [];
        $scale = $topology['transform']['scale'] ?? [1, 1];
        $translate = $topology['transform']['translate'] ?? [0, 0];
        $x = 0;
        $y = 0;
        $points = [];

        foreach ($rawArc as $point) {
            $x += (float)($point[0] ?? 0);
            $y += (float)($point[1] ?? 0);
            $points[] = [
                ($x * (float)$scale[0]) + (float)$translate[0],
                ($y * (float)$scale[1]) + (float)$translate[1]
            ];
        }

        return $arcRef < 0 ? array_reverse($points) : $points;
    }

    /**
     * Handles normalize nin processing for this API workflow.
     */
    private static function normalizeNin(mixed $value): string
    {
        return preg_replace('/\D+/', '', (string)$value) ?? '';
    }

    /**
     * Handles date or empty processing for this API workflow.
     */
    private static function dateOrEmpty(mixed $value): string
    {
        $date = trim((string)$value);
        if ($date === '') {
            return '';
        }

        $time = strtotime($date);
        return $time ? date('Y-m-d', $time) : '';
    }

    /**
     * Handles decode json object processing for this API workflow.
     */
    private static function decodeJsonObject(mixed $value): array
    {
        $decoded = json_decode((string)$value, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Handles cert status from payload processing for this API workflow.
     */
    private static function certStatusFromPayload(array $payload): string
    {
        return self::normalizeCertStatus(
            $payload['Cert_status'] ??
            $payload['cert_status'] ??
            $payload['certification_status'] ??
            $payload['status'] ??
            ''
        ) ?: 'NOT CERTIFIED';
    }

    /**
     * Handles normalize cert status processing for this API workflow.
     */
    private static function normalizeCertStatus(mixed $value): string
    {
        $status = strtoupper(trim((string)$value));

        if ($status === '') {
            return '';
        }

        $map = [
            'CERTIFIED' => 'CERTIFIED',
            'CONDITIONAL' => 'CONDITIONAL',
            'CONDITIONAL CERTIFIED' => 'CONDITIONAL',
            'CONDITIONAL_CERTIFIED' => 'CONDITIONAL',
            'CONDITIONALLY CERTIFIED' => 'CONDITIONAL',
            'EXPIRED' => 'EXPIRED',
            'EXPIRING SOON' => 'EXPIRING SOON',
            'NOT CERTIFIED' => 'NOT CERTIFIED',
            'NOT_CERTIFIED' => 'NOT CERTIFIED',
            'PENDING' => 'PENDING',
            'APPLIED' => 'APPLIED'
        ];

        return $map[$status] ?? $status;
    }

    /**
     * Handles latest certification history processing for this API workflow.
     */
    private static function latestCertificationHistory(mysqli $con, int $facId, string $nin): ?array
    {
        if (!self::tableExists($con, 'certification_history')) {
            return null;
        }

        if ($nin !== '') {
            $stmt = $con->prepare("
                SELECT *
                FROM certification_history
                WHERE fac_nin = ?
                ORDER BY history_id DESC
                LIMIT 1
            ");

            if ($stmt) {
                $stmt->bind_param('s', $nin);
                $stmt->execute();
                $result = $stmt->get_result();
                if ($result && $result->num_rows > 0) {
                    return $result->fetch_assoc();
                }
            }
        }

        if ($facId > 0) {
            $stmt = $con->prepare("
                SELECT *
                FROM certification_history
                WHERE fac_id_fk = ?
                ORDER BY history_id DESC
                LIMIT 1
            ");

            if ($stmt) {
                $stmt->bind_param('i', $facId);
                $stmt->execute();
                $result = $stmt->get_result();
                if ($result && $result->num_rows > 0) {
                    return $result->fetch_assoc();
                }
            }
        }

        return null;
    }

    /**
     * Handles facility where processing for this API workflow.
     */
    private static function facilityWhere(mysqli $con, array $filters): array
    {
        $where = ['1=1'];
        $types = '';
        $params = [];

        foreach ([
            'state_code' => 'f.state_code',
            'division' => 'f.division',
            'district' => 'f.Dist_Name',
            'block' => 'f.Block_Name',
            'facility_type' => 'f.Health_facilty_type'
        ] as $key => $column) {
            if (($filters[$key] ?? '') !== '') {
                $where[] = "{$column} = ?";
                $types .= $key === 'facility_type' || $key === 'state_code' ? 'i' : 's';
                $params[] = $key === 'facility_type' || $key === 'state_code' ? (int)$filters[$key] : (string)$filters[$key];
            }
        }

        $search = trim((string)($filters['search'] ?? ''));
        if ($search !== '') {
            $where[] = "(f.fac_name LIKE ? OR CAST(f.NIN_no AS CHAR) LIKE ? OR CAST(f.fac_id AS CHAR) LIKE ? OR f.Dist_Name LIKE ? OR f.Block_Name LIKE ?)";
            $like = '%' . $search . '%';
            $types .= 'sssss';
            array_push($params, $like, $like, $like, $like, $like);
        }

        return ['sql' => 'WHERE ' . implode(' AND ', $where), 'types' => $types, 'params' => $params];
    }

    /**
     * Handles cert where processing for this API workflow.
     */
    private static function certWhere(mysqli $con, array $filters): array
    {
        return self::facilityWhere($con, $filters);
    }

    /**
     * Returns one downloadable row for every saved assessment checkpoint response.
     */
    public static function assessmentResponseDetails(mysqli $con, array $filters = []): array
    {
        if (!self::tableExists($con, 'assessment_master')) return [];
        $responseTable = self::tableExists($con, 'assessment_response') ? 'assessment_response' : (self::tableExists($con, 'assessment_cycle_response') ? 'assessment_cycle_response' : '');
        if ($responseTable === '') return [];

        $assessmentColumn = self::columnExists($con, $responseTable, 'assessment_id') ? 'assessment_id' : 'cycle_id';
        $where = self::assessmentWhere($con, $filters);
        $assessmentId = (int)($filters['assessment_id'] ?? 0);
        if ($assessmentId > 0) {
            $where['sql'] .= ' AND a.assessment_id = ?';
            $where['types'] .= 'i';
            $where['params'][] = $assessmentId;
        }
        $responseValue = self::columnExists($con, $responseTable, 'response_value') ? 'r.response_value' : "''";
        $remarks = self::columnExists($con, $responseTable, 'remarks') ? 'r.remarks' : "''";

        $rows = self::rows($con, "
            SELECT a.assessment_id, a.fac_id_fk, a.assessment_name, a.framework_code, a.status, a.start_date, a.end_date, a.completed_on,
                   f.NIN_no, f.fac_name, f.state_name, f.Dist_Name AS district, f.Block_Name AS block, f.Health_facilty_type AS fac_type_id,
                   r.dept_id, r.checkpoint_id, {$responseValue} AS response_value,
                   COALESCE(r.score, 0) AS score, COALESCE(r.max_score, 0) AS max_score, {$remarks} AS remarks
            FROM assessment_master a
            INNER JOIN {$responseTable} r ON r.{$assessmentColumn} = a.assessment_id
            LEFT JOIN facilities f ON f.fac_id = a.fac_id_fk
            {$where['sql']}
            ORDER BY f.Dist_Name, f.Block_Name, f.fac_name, a.assessment_id DESC, r.dept_id, r.checkpoint_id
        ", $where['types'], $where['params']);

        $checkpointLabels = [];
        foreach ($rows as &$row) {
            $frameworkCode = (string)($row['framework_code'] ?: 'saqshi-nqas');
            $cacheKey = $frameworkCode . ':' . (int)$row['fac_type_id'] . ':' . (int)$row['dept_id'];
            if (!isset($checkpointLabels[$cacheKey])) {
                $checkpointLabels[$cacheKey] = [];
                try {
                    foreach (FrameworkEngine::load($frameworkCode)->getCheckpoints((int)$row['fac_type_id'], (int)$row['dept_id']) as $checkpoint) {
                        $checkpointLabels[$cacheKey][(string)($checkpoint['checkpoint_id'] ?? '')] = (string)($checkpoint['Checkpoint'] ?? $checkpoint['Measurable_Element'] ?? '');
                    }
                } catch (Throwable $e) {
                    // Retain the checkpoint ID in the export if its framework is unavailable.
                }
            }
            $row['checkpoint_label'] = $checkpointLabels[$cacheKey][(string)$row['checkpoint_id']] ?? '';
            unset($row['framework_code'], $row['fac_type_id']);
        }
        unset($row);
        return $rows;
    }

    /**
     * Handles assessment where processing for this API workflow.
     */
    private static function assessmentWhere(mysqli $con, array $filters): array
    {
        $hasFacilityFilter = false;
        foreach (['state_code', 'division', 'district', 'block', 'facility_type', 'search'] as $key) {
            if (trim((string)($filters[$key] ?? '')) !== '') {
                $hasFacilityFilter = true;
                break;
            }
        }

        if (!$hasFacilityFilter) {
            return [
                // Keep every monitorable assessment, including migrated records
                // whose source facility is not present in the local facility master.
                'sql' => "WHERE UPPER(COALESCE(a.status, '')) <> 'PENDING'",
                'types' => '',
                'params' => []
            ];
        }

        $ids = array_map(
            fn($facility) => (int)($facility['fac_id'] ?? 0),
            self::filteredFacilities($filters)
        );
        $ids = array_values(array_filter(array_unique($ids)));

        if (!$ids) {
            return ['sql' => 'WHERE 1=0', 'types' => '', 'params' => []];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        return [
            // PENDING assessor records are unclaimed class-selection drafts;
            // they are not state-monitorable assessment records.
            'sql' => "WHERE a.fac_id_fk IN ({$placeholders}) AND UPPER(COALESCE(a.status, '')) <> 'PENDING'",
            'types' => str_repeat('i', count($ids)),
            'params' => $ids
        ];
    }

    /**
     * Builds the lightweight filter used by the facility assessment dashboard cache.
     */
    private static function dashboardFacilityCacheWhere(array $filters): array
    {
        $where = ['1=1'];
        $types = '';
        $params = [];

        foreach ([
            'division' => 'c.division',
            'district' => 'c.district',
            'block' => 'c.block'
        ] as $key => $column) {
            if (($filters[$key] ?? '') !== '') {
                $where[] = "{$column} = ?";
                $types .= 's';
                $params[] = (string)$filters[$key];
            }
        }

        if (($filters['facility_type'] ?? '') !== '') {
            $where[] = 'c.facility_type_id = ?';
            $types .= 'i';
            $params[] = (int)$filters['facility_type'];
        }

        $search = trim((string)($filters['search'] ?? ''));
        if ($search !== '') {
            $where[] = '(c.facility_name LIKE ? OR c.nin_no LIKE ? OR CAST(c.fac_id AS CHAR) LIKE ? OR c.district LIKE ? OR c.block LIKE ?)';
            $like = '%' . $search . '%';
            $types .= 'sssss';
            array_push($params, $like, $like, $like, $like, $like);
        }

        return ['sql' => 'WHERE ' . implode(' AND ', $where), 'types' => $types, 'params' => $params];
    }

    /** Counts facilities with no completed checkpoint in any assessment in the current scope. */
    private static function facilitiesWithoutAssessment(mysqli $con, array $filters, bool $useFacilityCache): int
    {
        $facilityWhere = self::facilityWhere($con, $filters);
        $assessmentSource = $useFacilityCache
            ? 'dashboard_facility_assessment_cache c WHERE c.fac_id = f.fac_id AND c.checkpoint_completion_percent > 0'
            : "assessment_master c INNER JOIN assessment_response r ON r.assessment_id = c.assessment_id WHERE c.fac_id_fk = f.fac_id AND UPPER(COALESCE(c.status, '')) <> 'PENDING'";
        $row = self::one($con, "
            SELECT COUNT(*) AS facility_count
            FROM facilities f
            {$facilityWhere['sql']}
              AND NOT EXISTS (SELECT 1 FROM {$assessmentSource})
        ", $facilityWhere['types'], $facilityWhere['params']);
        return (int)($row['facility_count'] ?? 0);
    }

    /**
     * Handles action plan where processing for this API workflow.
     */
    private static function actionPlanWhere(mysqli $con, array $filters): array
    {
        return self::facilityWhere($con, $filters);
    }

    /**
     * Handles performance where processing for this API workflow.
     */
    private static function performanceWhere(mysqli $con, array $filters): array
    {
        $where = self::facilityWhere($con, $filters);
        if (($filters['month'] ?? '') !== '') {
            $where['sql'] .= ' AND pe.entry_month = ?';
            $where['types'] .= 'i';
            $where['params'][] = (int)$filters['month'];
        }
        if (($filters['year'] ?? '') !== '') {
            $where['sql'] .= ' AND pe.entry_year = ?';
            $where['types'] .= 'i';
            $where['params'][] = (int)$filters['year'];
        }
        return $where;
    }

    /**
     * Handles table exists processing for this API workflow.
     */
    private static function tableExists(mysqli $con, string $table): bool
    {
        $stmt = $con->prepare("
            SELECT COUNT(*) AS table_count
            FROM INFORMATION_SCHEMA.TABLES
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
        ");
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('s', $table);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        return (int)($row['table_count'] ?? 0) > 0;
    }

    /**
     * Handles column exists processing for this API workflow.
     */
    private static function columnExists(mysqli $con, string $table, string $column): bool
    {
        $stmt = $con->prepare("
            SELECT COUNT(*) AS column_count
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
              AND COLUMN_NAME = ?
        ");
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('ss', $table, $column);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        return (int)($row['column_count'] ?? 0) > 0;
    }

    /**
     * Returns department-status assessment reference column for the installed schema.
     */
    private static function departmentStatusAssessmentColumn(mysqli $con): string
    {
        return self::columnExists($con, 'assessment_department_status', 'assessment_id')
            ? 'assessment_id'
            : 'ass_period_id';
    }

    /**
     * Handles facility type id column processing for this API workflow.
     */
    private static function facilityTypeIdColumn(mysqli $con): ?string
    {
        if (!self::tableExists($con, 'facilities_type')) {
            return null;
        }

        foreach (['fac_type_id', 'facilities_type_id', 'f_id', 'id'] as $column) {
            if (self::columnExists($con, 'facilities_type', $column)) {
                return $column;
            }
        }

        return null;
    }

    /**
     * Handles cert facility column processing for this API workflow.
     */
    private static function certFacilityColumn(mysqli $con): string
    {
        foreach (['fac_id_fk', 'fac_id'] as $column) {
            if (self::columnExists($con, 'cert_details', $column)) {
                return $column;
            }
        }

        return 'fac_id';
    }

    /**
     * Handles scalar processing for this API workflow.
     */
    private static function scalar(mysqli $con, string $sql, string $types = '', array $params = []): mixed
    {
        $row = self::one($con, $sql, $types, $params);
        return $row ? reset($row) : 0;
    }

    /**
     * Handles one processing for this API workflow.
     */
    private static function one(mysqli $con, string $sql, string $types = '', array $params = []): array
    {
        $rows = self::rows($con, $sql, $types, $params);
        return $rows[0] ?? [];
    }

    /**
     * Handles rows processing for this API workflow.
     */
    private static function rows(mysqli $con, string $sql, string $types = '', array $params = []): array
    {
        $stmt = $con->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException('State query prepare failed: ' . $con->error);
        }
        if ($types !== '' && $params) {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $result = $stmt->get_result();
        return $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
    }

    /**
     * Handles percent processing for this API workflow.
     */
    private static function percent(float $value, float $total): float
    {
        return $total > 0 ? round(($value / $total) * 100, 2) : 0.0;
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CmsSetting extends Model
{
    public const GROUP_BRANDING = 'branding';

    public const GROUP_LETTERS = 'letters';

    public const GROUP_LEGAL = 'legal';

    public const GROUP_RULES = 'rules';

    public const GROUPS = [
        self::GROUP_BRANDING,
        self::GROUP_LETTERS,
        self::GROUP_LEGAL,
        self::GROUP_RULES,
    ];

    public const TYPE_TEXT = 'text';

    public const TYPE_TEXTAREA = 'textarea';

    public const TYPE_COLOR = 'color';

    public const TYPE_INTEGER = 'integer';

    public const TYPES = [
        self::TYPE_TEXT,
        self::TYPE_TEXTAREA,
        self::TYPE_COLOR,
        self::TYPE_INTEGER,
    ];

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'key',
        'group',
        'label',
        'value',
        'value_type',
        'updated_by',
    ];

    /**
     * The superadmin who last updated this setting.
     *
     * @return BelongsTo<User, $this>
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Default CMS definitions used by the seeder and public config fallback.
     *
     * @return array<int, array{key: string, group: string, label: string, value: string, value_type: string}>
     */
    public static function defaults(): array
    {
        return [
            // Branding
            [
                'key' => 'org_name',
                'group' => self::GROUP_BRANDING,
                'label' => 'Organization Name',
                'value' => 'Barangay Santolan BDRRMC',
                'value_type' => self::TYPE_TEXT,
            ],
            [
                'key' => 'app_tagline',
                'group' => self::GROUP_BRANDING,
                'label' => 'Application Tagline',
                'value' => 'Where Help Meets Hope',
                'value_type' => self::TYPE_TEXT,
            ],
            [
                'key' => 'org_address',
                'group' => self::GROUP_BRANDING,
                'label' => 'Office Address',
                'value' => 'Barangay Santolan Hall, Pasig City',
                'value_type' => self::TYPE_TEXT,
            ],
            [
                'key' => 'org_hotline',
                'group' => self::GROUP_BRANDING,
                'label' => 'Primary Command Center Hotline',
                'value' => '(02) 8551 5409',
                'value_type' => self::TYPE_TEXT,
            ],
            [
                'key' => 'signin_eyebrow',
                'group' => self::GROUP_BRANDING,
                'label' => 'Sign-In Hero Location Label',
                'value' => 'BARANGAY SANTOLAN · PASIG CITY',
                'value_type' => self::TYPE_TEXT,
            ],
            [
                'key' => 'signin_hero_description',
                'group' => self::GROUP_BRANDING,
                'label' => 'Sign-In Hero Description',
                'value' => 'E-Sagip gives disaster response teams one secure workspace for volunteer coordination, operations, attendance, and community information.',
                'value_type' => self::TYPE_TEXTAREA,
            ],
            [
                'key' => 'signin_highlight_1',
                'group' => self::GROUP_BRANDING,
                'label' => 'Sign-In Highlight 01',
                'value' => 'Real-time operation monitoring',
                'value_type' => self::TYPE_TEXT,
            ],
            [
                'key' => 'signin_highlight_2',
                'group' => self::GROUP_BRANDING,
                'label' => 'Sign-In Highlight 02',
                'value' => 'Verified volunteer participation',
                'value_type' => self::TYPE_TEXT,
            ],
            [
                'key' => 'signin_highlight_3',
                'group' => self::GROUP_BRANDING,
                'label' => 'Sign-In Highlight 03',
                'value' => 'Role-based administrative control',
                'value_type' => self::TYPE_TEXT,
            ],
            [
                'key' => 'signin_top_note',
                'group' => self::GROUP_BRANDING,
                'label' => 'Sign-In Top Badge',
                'value' => 'Official Barangay Santolan platform',
                'value_type' => self::TYPE_TEXT,
            ],
            [
                'key' => 'signin_card_eyebrow',
                'group' => self::GROUP_BRANDING,
                'label' => 'Sign-In Card Eyebrow',
                'value' => 'SECURE ADMIN PORTAL',
                'value_type' => self::TYPE_TEXT,
            ],
            [
                'key' => 'signin_welcome_title',
                'group' => self::GROUP_BRANDING,
                'label' => 'Sign-In Welcome Heading',
                'value' => 'Welcome!',
                'value_type' => self::TYPE_TEXT,
            ],
            [
                'key' => 'signin_welcome_subtitle',
                'group' => self::GROUP_BRANDING,
                'label' => 'Sign-In Welcome Subtitle',
                'value' => 'Sign in with your authorized E-Sagip administrator account.',
                'value_type' => self::TYPE_TEXT,
            ],
            [
                'key' => 'signin_button_label',
                'group' => self::GROUP_BRANDING,
                'label' => 'Sign-In Button Label',
                'value' => 'Sign in to E-Sagip',
                'value_type' => self::TYPE_TEXT,
            ],
            [
                'key' => 'signin_footnote',
                'group' => self::GROUP_BRANDING,
                'label' => 'Sign-In Footnote',
                'value' => 'Authorized Barangay Santolan personnel only. All activity is logged.',
                'value_type' => self::TYPE_TEXT,
            ],
            [
                'key' => 'ui_text_overrides',
                'group' => self::GROUP_BRANDING,
                'label' => 'Admin Portal UI Text Overrides (JSON)',
                'value' => '{}',
                'value_type' => self::TYPE_TEXTAREA,
            ],
            [
                'key' => 'primary_color',
                'group' => self::GROUP_BRANDING,
                'label' => 'Primary Brand Color',
                'value' => '#246BFD',
                'value_type' => self::TYPE_COLOR,
            ],

            // Letters, Emails & Certificate Wording
            [
                'key' => 'admin_welcome_subject',
                'group' => self::GROUP_LETTERS,
                'label' => 'Admin Account Welcome Email Subject',
                'value' => 'Your E-Sagip Administrator Account',
                'value_type' => self::TYPE_TEXT,
            ],
            [
                'key' => 'admin_welcome_body',
                'group' => self::GROUP_LETTERS,
                'label' => 'Admin Account Welcome Email Body',
                'value' => 'Welcome to E-Sagip. Sign in to the Admin Portal using your assigned email and temporary password, then change your password on first login.',
                'value_type' => self::TYPE_TEXTAREA,
            ],
            [
                'key' => 'volunteer_approved_message',
                'group' => self::GROUP_LETTERS,
                'label' => 'Volunteer Approval Message',
                'value' => 'Your volunteer registration has been approved by Barangay Santolan BDRRMC. You may now join operations and access readiness training.',
                'value_type' => self::TYPE_TEXTAREA,
            ],
            [
                'key' => 'volunteer_rejected_default',
                'group' => self::GROUP_LETTERS,
                'label' => 'Default Volunteer Rejection Note',
                'value' => 'Please upload a clearer photo of your valid government/school ID and live selfie, then resubmit your application.',
                'value_type' => self::TYPE_TEXTAREA,
            ],
            [
                'key' => 'certificate_title',
                'group' => self::GROUP_LETTERS,
                'label' => 'Service-Hour E-Certificate Title',
                'value' => 'Service-Hour E-Certificate',
                'value_type' => self::TYPE_TEXT,
            ],
            [
                'key' => 'certificate_body_template',
                'group' => self::GROUP_LETTERS,
                'label' => 'Service-Hour E-Certificate Body Template',
                'value' => 'This certifies that {name} ({code}) has rendered {hours} confirmed volunteer hours across {operations} operations.',
                'value_type' => self::TYPE_TEXTAREA,
            ],
            [
                'key' => 'certificate_signatory_name',
                'group' => self::GROUP_LETTERS,
                'label' => 'Certificate Signatory Name',
                'value' => 'Barangay Santolan BDRRMC Coordinator',
                'value_type' => self::TYPE_TEXT,
            ],
            [
                'key' => 'certificate_signatory_title',
                'group' => self::GROUP_LETTERS,
                'label' => 'Certificate Signatory Title',
                'value' => 'Disaster Risk Reduction & Management Office',
                'value_type' => self::TYPE_TEXT,
            ],

            // Legal, Privacy & Safety Copy
            [
                'key' => 'privacy_notice_en',
                'group' => self::GROUP_LEGAL,
                'label' => 'RA 10173 Data Privacy Notice (English)',
                'value' => 'Barangay Santolan BDRRMC collects your name, email, contact number, Santolan address, birthdate, skills, and valid ID solely to verify 18+ residency and coordinate disaster response under RA 10173.',
                'value_type' => self::TYPE_TEXTAREA,
            ],
            [
                'key' => 'privacy_notice_fil',
                'group' => self::GROUP_LEGAL,
                'label' => 'RA 10173 Data Privacy Notice (Filipino)',
                'value' => 'Kinokolekta ng Barangay Santolan BDRRMC ang iyong pangalan, email, numero, tirahan sa Santolan, kaarawan, kasanayan, at valid ID para lamang sa pagberipika ng 18+ na residente at koordinasyon ng pagtugon sa sakuna sa ilalim ng RA 10173.',
                'value_type' => self::TYPE_TEXTAREA,
            ],
            [
                'key' => 'safety_reminder_default',
                'group' => self::GROUP_LEGAL,
                'label' => 'Default Operation Safety Reminder',
                'value' => 'Wear closed shoes and protective gloves, stay with your assigned team lead, and prioritize personal safety at all times.',
                'value_type' => self::TYPE_TEXTAREA,
            ],
            [
                'key' => 'guide_welcome_message',
                'group' => self::GROUP_LEGAL,
                'label' => 'E-Sagip Guide Welcome Message',
                'value' => 'Ask me about Barangay Santolan preparedness tips, evacuation centers, emergency hotlines, or how to use E-Sagip. For active emergencies, call 911.',
                'value_type' => self::TYPE_TEXTAREA,
            ],

            // Operational Rules
            [
                'key' => 'min_volunteer_age',
                'group' => self::GROUP_RULES,
                'label' => 'Minimum Volunteer Age',
                'value' => '18',
                'value_type' => self::TYPE_INTEGER,
            ],
            [
                'key' => 'id_retention_days',
                'group' => self::GROUP_RULES,
                'label' => 'Valid ID Retention Days (RA 10173)',
                'value' => '30',
                'value_type' => self::TYPE_INTEGER,
            ],
        ];
    }

    /**
     * Build the grouped public config map, falling back to defaults for any missing keys.
     *
     * @return array<string, array<string, string|int|null>>
     */
    public static function publicConfig(): array
    {
        $grouped = [];
        foreach (self::GROUPS as $group) {
            $grouped[$group] = [];
        }

        foreach (self::defaults() as $item) {
            $grouped[$item['group']][$item['key']] = $item['value_type'] === self::TYPE_INTEGER
                ? (int) $item['value']
                : $item['value'];
        }

        $rows = self::query()->get(['key', 'group', 'value', 'value_type']);
        foreach ($rows as $row) {
            if (! isset($grouped[$row->group])) {
                continue;
            }
            $grouped[$row->group][$row->key] = $row->value_type === self::TYPE_INTEGER
                ? (int) $row->value
                : $row->value;
        }

        return $grouped;
    }
}

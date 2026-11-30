<?php
declare(strict_types=1);

/**
 * Upload templates, generated rather than kept as files.
 *
 * The headings below come from the same catalogue the importer matches
 * against. That is the whole point: a template kept as a separate file
 * drifts the moment a field is added, and the first anyone hears of it
 * is a column that silently fails to map. Generate it from the
 * definition and the two cannot disagree.
 *
 * CSV, not xlsx. Excel opens it directly, it needs no library on the
 * server, and it cannot arrive subtly corrupted the way a hand-built
 * zip archive can.
 */
final class TemplateService
{
    /**
     * This download's list code: year-month and four letters, e.g. 2609K7QX.
     *
     * Every ID the file makes carries it -- DIG-2609K7QX-0001 -- so two
     * files made from the same template can never share an ID. The old IDs
     * came from the row number (DIG-001 in every file, and a different
     * post's ID after a sort); these are fixed to their row and unique to
     * their file. One code per download, so the file name and the IDs
     * inside it agree.
     */
    private static ?string $listCode = null;

    public static function listCode(): string
    {
        if (self::$listCode === null) {
            $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
            $tail = '';
            for ($i = 0; $i < 4; $i++) {
                $tail .= $abc[random_int(0, strlen($abc) - 1)];
            }
            self::$listCode = date('ym') . $tail;
        }
        return self::$listCode;
    }

    /**
     * Each template: the sheet it mirrors, where it uploads, the
     * columns, one example row, and the notes that belong with it.
     */
    /*
     * The tracker's own sheets, column for column.
     *
     * Each column is [heading, explanation, required, formula]. A
     * formula makes the column derived: it fills itself in as soon as
     * the date beside it is typed, exactly as the tracker does, and
     * {row} becomes the row number.
     *
     * The derived columns are deliberately never marked required — a
     * person should not be filling them in at all.
     */
    private const TEMPLATES = [

        'retail-seminars' => [
            'sheet'   => 'Retail Seminars',
            'title'   => 'Retail Seminars Tracker',
            'upload'  => 'Activities \u{2192} Import Excel',
            'note'    => 'A seminar is late when it is held after its Planned Date. Planned and '
                       . 'Actual Attendees are kept as two separate figures, never netted off.',
            'section' => 'Detailed plan and execution. One row per seminar.',
            'columns' => [
                ['Seminar ID', 'Fills itself in from the row number as soon as a Planned Date is typed.', false,
                 '=IF({col:Planned Date}{row}="","","RET-{code}-{seq}")'],
                ['Planned Date', 'The day it was scheduled for. Lateness is measured against this.', true, null],
                ['Month #', 'Derived from the Planned Date.', false, '=IF({col:Planned Date}{row}="","",MONTH({col:Planned Date}{row}))'],
                ['Month', 'Derived from the Planned Date.', false, '=IF({col:Planned Date}{row}="","",TEXT({col:Planned Date}{row},"mmm"))'],
                ['Region', 'Rajshahi, Khulna, Dhaka-East and so on.', true, null],
                ['Territory / City', '', false, null],
                ['Venue', 'Where it was held.', false, null],
                ['Retail Segment / Dealer Type', 'Retailer, Dealer, Contractor.', false, null],
                ['Title', 'What to call this seminar in the register. Left blank, the head and '
                        . 'region name it.', false, null],
                ['Owner', 'A role: Regional Manager, Brand Manager.', false, null],
                ['Vendor', 'The agency or supplier, when one was engaged.', false, null],
                ['Priority', 'Low, Medium, High or Critical.', false, null],
                ['Due Date', 'A commitment date, when there is one separate from the plan.', false, null],
                ['Planned Attendees', 'How many were expected.', false, null],
                ['Budget Plan', 'Planned cost in BDT.', false, null],
                ['Status', 'Planned, Completed, Cancelled or Blocked.', false, null],
                ['Execution Date', 'The day it actually happened.', false, null],
                ['Actual Attendees', 'How many came.', false, null],
                ['Actual Spend', 'What it actually cost, in BDT.', false, null],
                ['Timeliness', 'Worked out from the two dates. The system recalculates it on '
                             . 'upload and does not read this column.', false,
                 '=IF({col:Planned Date}{row}="","",IF({col:Execution Date}{row}="",'
                 . 'IF({col:Planned Date}{row}<TODAY(),"Overdue","Pending"),'
                 . 'IF({col:Execution Date}{row}<={col:Planned Date}{row},"On Time","Late")))'],
                ['Proof Link', '', false, null],
                ['Issue / Next Action', '', false, null],
            ],
            'example' => ['', '2026-01-03', '', '', 'Rajshahi', 'Bogura', 'Hotel Naz Garden',
                          'Retailer', 'Bogura retailer seminar', 'Regional Manager',
                          'Vertex Events', 'Medium', '', '50', '113700', 'Completed',
                          '2026-01-03', '47', '113700', '', 'https://drive.example/ret-001', ''],
        ],

        'gift-stock' => [
            'sheet'   => 'Gift Stock',
            'title'   => 'Gift & Media Stock Count',
            'upload'  => 'Gifts & Stock \\u{2192} Import stock',
            'note'    => 'A count, not a ledger. Closing Stock is the only figure the register '
                       . 'treats as the balance. Received and Issued are booked as stock in and stock '
                       . 'out on that date; the count only files what they do not explain. Uploading the same date '
                       . 'twice corrects that date rather than adding to it.',
            'section' => 'One row per item per count date.',
            'columns' => [
                ['Reporting Date', 'The day this count was taken. Leave the whole column blank '
                                 . 'if every row is the same date and you set that date in the '
                                 . 'import box instead.', false, null],
                ['Unit', 'Whose stock this is: A1 Polymer, Anwar Cement, Anwar Ispat or Anwar '
                       . 'Cement Sheet. AOPL, ACL, AIL and ACSL are understood. Leave it blank '
                       . 'and the rows count as the unit you are signed in to. Rows naming a '
                       . 'different unit are set aside, not loaded \u{2014} upload the same file '
                       . 'again from that unit.', false, null],
                ['Category', 'Gift or Media. The factory sheet calls this G&M.', true, null],
                ['Item Code', 'The factory code (990006). Leave blank if the sheet has none and '
                            . 'one is worked out from the name.', false, null],
                ['Item Name', 'Exactly as the factory writes it, WITHOUT the unit suffix. Write '
                            . '\u{201C}Cap\u{201D}, not \u{201C}Cap (AOP)\u{201D} \u{2014} put the unit in the Unit '
                            . 'column, and the same item can then be counted across units.',
                 true, null],
                ['Unit of Measure', 'Pcs, Set, Box, Pkt.', true, null],
                ['Opening Stock', 'Balance carried in. Kept for the record; nothing is derived '
                                . 'from it.', false, null],
                ['Received', 'Added since the last count. Booked as stock in on the Reporting Date.', false, null],
                ['Issued', 'Given out since the last count. Booked as stock out on the Reporting Date.', false, null],
                ['Closing Stock', 'The balance being reported. This is the figure that counts, '
                                . 'and the one the register files the movement against.',
                 true, null],
                ['Rate', 'Cost per unit. Leave blank where the factory gives none, and Value '
                       . 'stays empty rather than reading as zero.', false, null],
                ['Value', 'Works itself out from Closing Stock \u{00D7} Rate. Leave it alone.', false,
                 '=IF({col:Closing Stock}{row}="","",IF({col:Rate}{row}="","",'
                 . '{col:Closing Stock}{row}*{col:Rate}{row}))'],
                ['Location', 'The store or depot the count was taken in.', false, null],
                ['Source Ref', 'Challan or document number, when there is one.', false, null],
                ['Remarks', '', false, null],
            ],
            'example' => ['2026-09-13', 'AOPL', 'Gift', '990006', 'Blanket', 'Pcs',
                          '1725', '0', '204', '1521', '280', '', 'Char Bausia, Gazaria',
                          'Media-23/190', ''],
        ],

        'plumber-seminars' => [
            'sheet'   => 'Plumber Seminars',
            'title'   => 'Plumber Seminars Tracker',
            'upload'  => 'Activities \u{2192} Import Excel',
            'note'    => 'Same shape as the retail sheet. The segment column names the plumber '
                       . 'group rather than the retail segment.',
            'section' => 'Detailed plan and execution. One row per seminar.',
            'columns' => [
                ['Seminar ID', 'Fills itself in from the row number as soon as a Planned Date is typed.', false,
                 '=IF({col:Planned Date}{row}="","","PLB-{code}-{seq}")'],
                ['Planned Date', 'The day it was scheduled for.', true, null],
                ['Month #', 'Derived from the Planned Date.', false, '=IF({col:Planned Date}{row}="","",MONTH({col:Planned Date}{row}))'],
                ['Month', 'Derived from the Planned Date.', false, '=IF({col:Planned Date}{row}="","",TEXT({col:Planned Date}{row},"mmm"))'],
                ['Region', '', true, null],
                ['Territory / City', '', false, null],
                ['Venue', 'Where it was held.', false, null],
                ['Plumber Group / Contractor Type', 'Plumber, Mistri, Contractor.', false, null],
                ['Title', 'What to call this seminar in the register.', false, null],
                ['Owner', '', false, null],
                ['Vendor', 'The agency or supplier, when one was engaged.', false, null],
                ['Priority', 'Low, Medium, High or Critical.', false, null],
                ['Due Date', 'A commitment date, when there is one separate from the plan.', false, null],
                ['Planned Attendees', '', false, null],
                ['Budget Plan', 'Planned cost in BDT.', false, null],
                ['Status', 'Planned, Completed, Cancelled or Blocked.', false, null],
                ['Execution Date', '', false, null],
                ['Actual Attendees', '', false, null],
                ['Actual Spend', 'What it actually cost, in BDT.', false, null],
                ['Timeliness', 'Worked out from the two dates. The system recalculates it on '
                             . 'upload and does not read this column.', false,
                 '=IF({col:Planned Date}{row}="","",IF({col:Execution Date}{row}="",'
                 . 'IF({col:Planned Date}{row}<TODAY(),"Overdue","Pending"),'
                 . 'IF({col:Execution Date}{row}<={col:Planned Date}{row},"On Time","Late")))'],
                ['Proof Link', '', false, null],
                ['Issue / Next Action', '', false, null],
            ],
            'example' => ['', '2026-02-11', '', '', 'Khulna', 'Jashore', 'Jashore Club',
                          'Plumber', 'Jashore plumber meet', 'Regional Manager', '',
                          'Medium', '', '70', '86380', 'Completed', '2026-02-11',
                          '66', '86380', '', '', ''],
        ],

        'digital-content' => [
            'sheet'   => 'Digital Content Calendar',
            'title'   => 'Digital Content Calendar',
            'upload'  => 'Activities \u{2192} Import Excel',
            'note'    => 'One row per POST: what was made and published. Lateness is measured '
                       . 'against the Planned Publish Date. Budget Plan and Actual Spend are the '
                       . 'production cost only. Money paid to boost or advertise a post is NOT '
                       . 'entered here -- it is media buying: use the Media Buying template, '
                       . 'Media Head "Digital Media Buying", one row per buy.',
            'section' => 'One row per post. Digital content only -- no media buying.',
            'columns' => [
                ['Content ID', 'Fills itself in as soon as a Planned Publish Date is typed. '
                             . 'Leave it alone \u{2014} it is what lets you export this sheet, '
                             . 'correct it and upload it again as an update rather than a '
                             . 'second copy.', false,
                 '=IF({col:Planned Publish Date}{row}="","","DIG-{code}-{seq}")'],
                ['Planned Publish Date', 'When the post was scheduled to go out.', true, null],
                ['Month #', 'Derived from the Planned Publish Date.', false,
                 '=IF({col:Planned Publish Date}{row}="","",MONTH({col:Planned Publish Date}{row}))'],
                ['Month', 'Derived from the Planned Publish Date.', false,
                 '=IF({col:Planned Publish Date}{row}="","",TEXT({col:Planned Publish Date}{row},"mmm"))'],
                ['Slot #', 'Which of the month\'s content slots this fills.', false, null],
                ['Topic / Hook', 'The angle or theme of the post. This is what the register '
                               . 'shows as the title.', false, null],
                ['Content Type', 'Product Education, Offer/Promotion, Brand Awareness. This is '
                               . 'the kind of post, not the workstream.', false, null],
                ['Platform', 'Facebook, Instagram, YouTube, TikTok, Website.', false, null],
                ['Region', 'Leave blank for national content. Fill it only when a post is '
                         . 'made for one region.', false, null],
                ['Design Required?', 'Yes or No. Say Yes and the design belongs in Design '
                                   . 'Approvals as well.', false, null],
                ['Design ID', 'The DSN- code from Design Approvals, when one was raised.',
                 false, null],
                ['Owner', 'A role: Brand Manager, Digital Lead.', false, null],
                ['Vendor', 'The agency that produced it, when it was not made in house.',
                 false, null],
                ['Priority', 'Low, Medium, High or Critical.', false, null],
                ['Due Date', 'A commitment date, when there is one separate from the plan.',
                 false, null],
                ['Planned Qty', 'How many posts this row plans. One, for a single post.',
                 false, null],
                ['Budget Plan', 'Planned production cost in BDT \u{2014} shoot, edit, agency '
                              . 'fee. Not the boost: a boost is a media buy.', false, null],
                ['Status', 'Planned, In Design, Approved, Scheduled, Published, Cancelled '
                         . 'or Blocked.', false, null],
                ['Actual Publish Date', 'When it actually went out.', false, null],
                ['Actual Qty', 'How many posts actually went out.', false, null],
                ['Actual Spend', 'What production actually cost, in BDT.', false, null],
                ['Timeliness', 'Worked out from the two dates and the status. The system '
                             . 'recalculates it on upload and does not read this column.', false,
                 '=IF({col:Planned Publish Date}{row}="","",IF({col:Status}{row}="Published",'
                 . 'IF({col:Actual Publish Date}{row}<={col:Planned Publish Date}{row},"On Time","Late"),'
                 . 'IF({col:Status}{row}="Cancelled","Cancelled",'
                 . 'IF(TODAY()>{col:Planned Publish Date}{row},"Overdue","Pending"))))'],
                ['Content Link', 'Link to the published post.', false, null],
                ['Notes', 'Anything the next person needs to know.', false, null],
            ],
            'example' => ['', '2026-03-05', '', '', '1', 'Eid product care tips',
                          'Product Education', 'Facebook', '', 'Yes', 'DSN-004',
                          'Brand Manager', 'Vertex Media', 'Medium', '', '1',
                          '18000', 'Published', '2026-03-05', '1', '17500',
                          '', 'https://facebook.com/post/123', ''],
        ],

        'execution-log' => [
            'sheet'   => 'Execution Log',
            'title'   => 'Execution Log',
            'upload'  => 'Activities \u{2192} Import Excel',
            'note'    => 'The running record behind the trackers: updates, insights, blockers '
                       . 'and what happens next. Market visits, TV/ATL and digital media spend '
                       . 'are logged here rather than in a sheet of their own, which is why the '
                       . 'Dashboard reads its media spend from this sheet.',
            'section' => 'One row per update.',
            'columns' => [
                ['Log ID', 'Fills itself in as soon as a Planned Date is typed. Leave it alone '
                         . '\u{2014} it is what lets the same row be corrected and re-uploaded '
                         . 'rather than duplicated.', false,
                 '=IF({col:Planned Date}{row}="","","LOG-{code}-{seq}")'],
                ['Planned Date', 'The day the work was planned for. Lateness is measured '
                               . 'against this.', true, null],
                ['Month #', 'Derived from the Planned Date.', false,
                 '=IF({col:Planned Date}{row}="","",MONTH({col:Planned Date}{row}))'],
                ['Month', 'Derived from the Planned Date.', false,
                 '=IF({col:Planned Date}{row}="","",TEXT({col:Planned Date}{row},"mmm"))'],
                ['Workstream', 'Retail Seminar, Plumber Seminar, Digital Content, POSM/OOH, '
                             . 'TV/ATL, Market Visit, Insights or Other.', true, null],
                ['Linked ID', 'The RET-, PLB-, DIG-, POSM- or DSN- code this update is about, '
                            . 'when it is about one.', false, null],
                ['Region', 'Must match a region on the Lists sheet.', false, null],
                ['Territory / City', '', false, null],
                ['Title', 'What was done. This is what the register shows.', false, null],
                ['Owner', 'Who owns it.', false, null],
                ['Vendor', 'Agency or supplier, when one was engaged.', false, null],
                ['Priority', 'Low, Medium, High or Critical.', false, null],
                ['Due Date', 'When the next action is due.', false, null],
                ['Planned Qty', 'What was planned, in whatever the workstream counts.',
                 false, null],
                ['Budget Plan', 'What it was expected to cost, in BDT.', false, null],
                ['Boost Amount', 'Media buying or paid promotion, in BDT. Kept apart from '
                               . 'production cost.', false, null],
                ['Status', 'Planned, Initiated, In Progress, Completed, Cancelled or Blocked.',
                 false, null],
                ['Execution Date', 'The day it actually happened.', false, null],
                ['Actual Qty', 'What was actually done.', false, null],
                ['Actual Spend', 'What it actually cost, in BDT.', false, null],
                ['Boost Reach', 'People reached by the paid promotion.', false, null],
                ['Key Result / Insight', 'What was learnt. This is the column the Insights '
                                       . 'workstream exists for. It is kept on the record as '
                                       . 'an extra field.', false, null],
                ['Issue / Next Action', 'What is in the way, and what happens next.', false, null],
                ['Proof Link', 'Evidence of the work.', false, null],
                ['Action Timeliness', 'Worked out from the two dates. The system recalculates '
                                    . 'it on upload and does not read this column.', false,
                 '=IF({col:Planned Date}{row}="","",IF({col:Execution Date}{row}="",'
                 . 'IF({col:Planned Date}{row}<TODAY(),"Overdue","Pending"),'
                 . 'IF({col:Execution Date}{row}<={col:Planned Date}{row},"On Time","Late")))'],
            ],
            'example' => ['', '2026-03-12', '', '', 'Market Visit', '', 'Rajshahi', 'Bogura',
                          'Dealer counter visit, Boalia', 'Regional Manager', '', 'Medium',
                          '2026-03-20', '2', '5000', '', 'Completed', '2026-03-12', '2',
                          '4500', '',
                          'Two dealers asked for pipe-fitting demo material',
                          'Raise POSM request', 'https://drive.google.com/proof', ''],
        ],

        'posm-ooh' => [
            'sheet'   => 'POSM & OOH',
            'title'   => 'POSM & OOH Tracker',
            'upload'  => 'Assets \u{2192} Import Excel for standing signs \u{00b7} Activities \u{2192} Import Excel for consumables',
            'note'    => 'Lateness is measured against Actual Install Date versus Planned Install Date. '
                       . 'Initiation Date is when the order was raised and is never used to judge it.',
            'section' => 'One row per POSM or OOH item.',
            'columns' => [
                ['POSM ID', 'Fills itself in as soon as a Planned Install Date is typed.', false,
                 '=IF({col:Planned Install Date}{row}="","","POSM-{code}-{seq}")'],
                ['Asset Type', 'Shop Sign, Billboard, Sticker, Festoon, Certificate.', true, null],
                ['Planned Install Date', 'When it was scheduled.', true, null],
                ['Month #', 'Derived.', false, '=IF({col:Planned Install Date}{row}="","",MONTH({col:Planned Install Date}{row}))'],
                ['Month', 'Derived.', false, '=IF({col:Planned Install Date}{row}="","",TEXT({col:Planned Install Date}{row},"mmm"))'],
                ['Region', '', true, null],
                ['Territory / City', '', false, null],
                ['Location / Outlet', 'The shop or site. For a shop sign, the dealer name.', false, null],
                ['Title', 'What to call this run in the register. Left blank, the asset type '
                        . 'and outlet name it.', false, null],
                ['Owner', 'Who owns it: Regional Manager, Brand Manager.', false, null],
                ['Priority', 'Low, Medium, High or Critical.', false, null],
                ['Due Date', 'A commitment date, when there is one separate from the plan.', false, null],
                ['Planned Qty', '', false, null],
                ['Initiated Qty', 'Ordered. The gap to Installed Qty is reported as outstanding.', false, null],
                ['Installed Qty', '', false, null],
                ['Status', 'Planned, Initiated, Installed, Cancelled, Blocked.', false, null],
                ['Initiation Date', 'When the order was raised. Never used to judge lateness.', false, null],
                ['Actual Install Date', '', false, null],
                ['Timeliness', 'Worked out from the two dates. The system recalculates it on '
                             . 'upload and does not read this column.', false,
                 '=IF({col:Planned Install Date}{row}="","",IF({col:Actual Install Date}{row}="",'
                 . 'IF({col:Planned Install Date}{row}<TODAY(),"Overdue","Pending"),'
                 . 'IF({col:Actual Install Date}{row}<={col:Planned Install Date}{row},"On Time","Late")))'],
                ['Vendor', '', false, null],
                ['Budget Plan', 'Planned cost in BDT.', false, null],
                ['Actual Spend', 'What it actually cost, in BDT.', false, null],
                ['Proof Link', '', false, null],
                ['Blocker / Next Action', '', false, null],
            ],
            'example' => ['', 'Shop Sign', '2026-02-01', '', '', 'Rajshahi', 'Bogura',
                          'Rahim Traders', 'Bogura shop sign run', 'Regional Manager',
                          'High', '', '5000', '4800', '4200', 'Installed',
                          '2026-02-03', '2026-02-18', '', 'Vertex Media', '150000',
                          '148500', 'https://drive.example/posm-001', ''],
        ],

        'design-approvals' => [
            'sheet'   => 'Design Approvals',
            'title'   => 'Design Approvals Tracker',
            'upload'  => 'Design Approvals \u{2192} Import Excel',
            'note'    => 'Ageing Days and Timeliness fill themselves in here and are recalculated by '
                       . 'the system on upload, so they cannot go stale.',
            'section' => 'One row per design request.',
            'columns' => [
                ['Design ID', 'Fills itself in as soon as a Request Date is typed.', false,
                 '=IF({col:Request Date}{row}="","","DSN-{code}-{seq}")'],
                ['Request Date', 'When it was raised.', true, null],
                ['Due Date', 'Overdue is worked out from this against today.', false, null],
                ['Due Month #', 'Derived.', false, '=IF({col:Due Date}{row}="","",MONTH({col:Due Date}{row}))'],
                ['Due Month', 'Derived.', false, '=IF({col:Due Date}{row}="","",TEXT({col:Due Date}{row},"mmm"))'],
                ['Workstream', 'Retail Seminars, Digital Content, POSM & OOH.', false, null],
                ['Linked ID', 'The record this design is for.', false, null],
                ['Asset Type', 'Shop Sign, Billboard, Social Post, Video, Leaflet.', false, null],
                ['Design Name / Brief', '', true, null],
                ['Requested By', '', false, null],
                ['Designer', '', false, null],
                ['Approval Owner', '', false, null],
                ['Stage', 'Brief, Draft, Review, Final.', false, null],
                ['Status', 'Not Started, In Design, Submitted, Approved, Rejected.', false, null],
                ['Priority', 'Low, Medium, High, Critical.', false, null],
                ['Submitted Date', '', false, null],
                ['Approved Date', '', false, null],
                ['Ageing Days', 'Derived from the request date.', false,
                 '=IF({col:Request Date}{row}="","",IF({col:Approved Date}{row}="",'
                 . 'TODAY()-{col:Request Date}{row},{col:Approved Date}{row}-{col:Request Date}{row}))'],
                ['Timeliness', 'Derived.', false,
                 '=IF({col:Due Date}{row}="","",IF({col:Status}{row}="Approved",'
                 . 'IF({col:Approved Date}{row}<={col:Due Date}{row},"On Time","Late"),'
                 . 'IF({col:Due Date}{row}<TODAY(),"Overdue","Pending")))'],
                ['Blocker / Next Action', '', false, null],
                ['File / Proof Link', '', false, null],
            ],
            'example' => ['', '2026-04-01', '2026-04-20', '', '', 'POSM & OOH', 'POSM-014',
                          'Shop Sign', 'Eid shop sign artwork', 'Brand Manager',
                          'In-house design', 'Head of Marketing', 'Final', 'Approved',
                          'High', '2026-04-10', '2026-04-18', '', '', '',
                          'https://drive.example/dsn-001'],
        ],

        'media-buying' => [
            'sheet'   => 'Media Buying',
            'title'   => 'Media Buying Plan & Actuals',
            'upload'  => 'Media Buying \u{2192} Import Excel (or Activities \u{2192} Import Excel)',
            'note'    => 'One row per media BUY: a TVC flight, a news-clip package, a press insertion, a '
                       . 'Facebook or YouTube boost. Digital content (the posts themselves) is not a media '
                       . 'buy and has its own template. The Media Head column decides where each row is counted. '
                       . 'Re-uploading a corrected copy updates the same rows; the Media ID column '
                       . 'fills itself in, and an exported sheet keeps the register code so it can be '
                       . 'edited and uploaded back.',
            'section' => 'Media buying plan and actuals. One row per buy.',
            'columns' => [
                ['Media ID', 'Fills itself in as soon as a Start Date is typed. Keep it when you edit '
                           . 'and re-upload, so the same row is updated.', false,
                 '=IF({col:Start Date}{row}="","","MED-{code}-{seq}")'],
                ['Media Head', 'Which media head this buy is counted under.', true, null],
                ['Campaign', 'Election, Ramadan, FIFA World Cup 2026 ...', false, null],
                ['Title / Placement', 'What was bought: "TVC on Channel i during FIFA", "Front-page strip".', true, null],
                ['Channel / Publication', 'The TV channel, newspaper, portal or agency. A new name is added '
                                        . 'to the vendor list.', true, null],
                ['Platform', 'TV, Newspaper, Facebook, YouTube, Radio, Online portal.', false, null],
                ['Content Type', 'TVC, News clip, Photo card, Sponsorship, Press ad, Talk show.', false, null],
                ['Start Date', 'First day on air or in print. Lateness is not judged for media.', true, null],
                ['End Date', 'Last day on air, or the publication date. Leave blank while running.', false, null],
                ['Month #', 'Derived from the Start Date.', false, '=IF({col:Start Date}{row}="","",MONTH({col:Start Date}{row}))'],
                ['Month', 'Derived from the Start Date.', false, '=IF({col:Start Date}{row}="","",TEXT({col:Start Date}{row},"mmm"))'],
                ['Region', 'Leave blank for national media.', false, null],
                ['Planned Spots', 'Spots, insertions or boosts booked.', false, null],
                ['Spots Aired', 'How many actually ran.', false, null],
                ['Budget Plan', 'Planned cost in BDT.', false, null],
                ['Actual Spend', 'Invoiced cost in BDT. For a boost, the amount spent on it.', false, null],
                ['Reach', 'People reached, from the channel or platform report.', false, null],
                ['Status', 'Planned, Scheduled, Published, Completed or Cancelled.', false, null],
                ['Proof Link', 'Telecast certificate, clipping or post link.', false, null],
                ['Remarks', '', false, null],
            ],
            'example' => ['', '', 'FIFA World Cup 2026', 'TVC on Channel i during match breaks', 'Channel i',
                          'TV', 'TVC', '2026-06-11', '2026-07-19', '', '', '', '120', '118',
                          '2875000', '2875000', '', 'Completed', '', ''],
        ],

        'sales' => [
            'sheet'   => 'Sales Data',
            'title'   => 'Sales Figures',
            'upload'  => 'Sales Data \u{2192} Paste from Excel',
            'note'    => 'One row per division per period. Re-entering the same period updates it '
                       . 'rather than adding a second figure.',
            'section' => 'One row per division and period.',
            'columns' => [
                ['Period Start', 'First day of the month, quarter or year.', true, null],
                ['Grain', 'Month, Quarter or Year. Defaults to Month.', false, null],
                ['Month #', 'Derived.', false, '=IF({col:Period Start}{row}="","",MONTH({col:Period Start}{row}))'],
                ['Month', 'Derived.', false, '=IF({col:Period Start}{row}="","",TEXT({col:Period Start}{row},"mmm"))'],
                ['Region', '', false, null],
                ['Category', 'uPVC, cPVC, fittings. Blank means all products.', false, null],
                ['Sales Value', 'In BDT.', false, null],
                ['Sales Quantity', '', false, null],
                ['Market Share', 'A percentage between 0 and 100.', false, null],
                ['Source', 'ERP export, agency report.', false, null],
            ],
            'example' => ['2026-04-01', 'Month', '', '', 'Rajshahi', 'uPVC',
                          '12500000', '84000', '18.4', 'ERP export'],
        ],

        'budget' => [
            'sheet'   => 'Budget',
            'title'   => 'Marketing Budget',
            'upload'  => 'Budget & Cost \u{2192} Annual budget \u{2192} Import budget workbook',
            'note'    => 'One row per budget head, twelve monthly figures across. Add a row named '
                       . 'X (Projected) holding projected turnover and budget as a percentage of '
                       . 'sales is worked out for you. A TOTAL row is ignored on upload \u{2014} the total '
                       . 'is summed from the lines so it cannot disagree with them.',
            'section' => 'One row per budget head.',
            'columns' => [
                ['Activity Type', 'The budget head: TV, Press, Outdoor, POSM, Gift.', true, null],
                ['Activity Description', 'Free text, kept as written.', false, null],
                ['Jan', '', false, null], ['Feb', '', false, null], ['Mar', '', false, null],
                ['Apr', '', false, null], ['May', '', false, null], ['Jun', '', false, null],
                ['Jul', '', false, null], ['Aug', '', false, null], ['Sep', '', false, null],
                ['Oct', '', false, null], ['Nov', '', false, null], ['Dec', '', false, null],
                ['Total', 'Derived from the twelve months.', false, '=SUM({col:Jan}{row}:{col:Dec}{row})'],
            ],
            'example' => ['TV', 'TVC, Talk Show, L-Shape', '7000000', '7000000', '7000000',
                          '4000000', '', '', '', '4000000', '4000000', '4000000',
                          '4000000', '4000000', ''],
        ],

        'annual-targets' => [
            'sheet'   => 'Annual Calendar',
            'title'   => 'Annual Calendar \u{2014} volume targets',
            'upload'  => 'Budget & Cost \u{2192} Volume targets \u{2192} Paste from Annual Calendar',
            'note'    => 'How much work is planned, not how much money. One row per workstream.',
            'section' => 'One row per workstream.',
            'columns' => [
                ['Workstream', 'Matched to an activity head by name.', true, null],
                ['Jan', '', false, null], ['Feb', '', false, null], ['Mar', '', false, null],
                ['Apr', '', false, null], ['May', '', false, null], ['Jun', '', false, null],
                ['Jul', '', false, null], ['Aug', '', false, null], ['Sep', '', false, null],
                ['Oct', '', false, null], ['Nov', '', false, null], ['Dec', '', false, null],
                ['Total', 'Derived from the twelve months.', false, '=SUM({col:Jan}{row}:{col:Dec}{row})'],
            ],
            'example' => ['Retail seminars target', '6', '8', '8', '8', '6', '3',
                          '8', '8', '8', '8', '6', '3', ''],
        ],
    ];

    /* ============================================================
       ONE TEMPLATE PER ACTIVITY HEAD OF THE SIGNED-IN UNIT

       The fixed templates above are A1 Polymer's tracker tabs. Anwar
       Cement has "Electronic Media", Ispat has "IHB Seminars", Cement
       Sheet has "Carpenter Seminar" -- and for those the person had to
       pick the nearest A1 sheet, whose tab name then decided the head:
       a file downloaded as "Retail Seminars" and filled with electronic
       media spend loaded as retailer seminars. That is the "wrong file"
       complaint, and it is answered by generating a template for every
       head the unit actually has. The tab is named after the head, and
       an Activity Head column fills itself in on every row, so the
       importer reads the right head whichever way it looks.

       Keys are head-<id>, so they never collide with the fixed ones.
    ============================================================ */

    private static ?array $headCache = null;

    private static function headTemplates(): array
    {
        if (self::$headCache !== null) {
            return self::$headCache;
        }

        $out = [];

        try {
            $types = Sbu::idOrNull() ? MasterService::activityTypes() : [];
        } catch (Throwable $e) {
            $types = [];
        }

        foreach ($types as $t) {
            $name   = clean_text((string)$t['name']);
            $code   = (string)$t['code'];
            $prefix = strtoupper(substr((string)preg_replace('/[^A-Z]/i', '', $code), 0, 3)) ?: 'ACT';
            $region = (int)($t['requires_region'] ?? 1) === 1;
            $quoted = '"' . str_replace('"', '""', $name) . '"';

            /* Excel: 31 characters, none of : \ / ? * [ ] */
            $sheet = trim(mb_substr((string)preg_replace('~[:\\\\/?*\\[\\]]+~u', ' ', $name), 0, 31));

            $out['head-' . (int)$t['id']] = [
                'sheet'   => $sheet !== '' ? $sheet : 'Activities',
                'title'   => $name . ' Tracker',
                'upload'  => 'Activities \u{2192} Import Excel',
                'note'    => 'One row per ' . $name . ' activity for ' . Sbu::name() . '. The Activity Head '
                           . 'column fills itself in, so these rows load under the right head whatever '
                           . 'the tab is called. Re-uploading a corrected copy updates the same rows.',
                'section' => 'Detailed plan and execution. One row per activity.',
                'head'    => $name,
                'columns' => [
                    ['Activity ID', 'Fills itself in from the row number as soon as a Planned Date is typed. '
                                  . 'The same ID with a different Planned Date is a different activity.', false,
                     '=IF({col:Planned Date}{row}="","","' . $prefix . '-{code}-{seq}")'],
                    ['Activity Head', 'Filled in for you.', false,
                     '=IF({col:Planned Date}{row}="","",' . $quoted . ')'],
                    ['Planned Date', 'The day it was scheduled for. Lateness is measured against this.', true, null],
                    ['Month #', 'Derived from the Planned Date.', false, '=IF({col:Planned Date}{row}="","",MONTH({col:Planned Date}{row}))'],
                    ['Month', 'Derived from the Planned Date.', false, '=IF({col:Planned Date}{row}="","",TEXT({col:Planned Date}{row},"mmm"))'],
                    ['Region', 'A division of ' . Sbu::name() . ', spelled as on the master list.', $region, null],
                    ['Territory / City', 'A territory under that region. A new name is added to the list under the region.', false, null],
                    ['Venue', 'Where it was held or placed.', false, null],
                    ['Segment', 'Who it was for: Retailer, Dealer, Contractor, Plumber, Mason ...', false, null],
                    ['Title', 'What to call this in the register. Left blank, the head and region name it.', false, null],
                    ['Description', 'A short note, kept on the record.', false, null],
                    ['Owner', 'A role: Regional Manager, Brand Manager.', false, null],
                    ['Vendor', 'The agency or supplier, when one was engaged.', false, null],
                    ['Priority', 'Low, Medium, High or Critical.', false, null],
                    ['Due Date', 'A commitment date, when there is one separate from the plan.', false, null],
                    ['Planned Qty', 'Attendees, pieces, spots -- whatever this head counts.', false, null],
                    ['Budget Plan', 'Planned cost in BDT.', false, null],
                    ['Status', 'Planned, Completed, Cancelled or Blocked.', false, null],
                    ['Execution Date', 'The day it actually happened.', false, null],
                    ['Actual Qty', '', false, null],
                    ['Actual Spend', 'What it actually cost, in BDT.', false, null],
                    ['Timeliness', 'Worked out from the two dates. The system recalculates it on '
                                 . 'upload and does not read this column.', false,
                     '=IF({col:Planned Date}{row}="","",IF({col:Execution Date}{row}="",'
                     . 'IF({col:Planned Date}{row}<TODAY(),"Overdue","Pending"),'
                     . 'IF({col:Execution Date}{row}<={col:Planned Date}{row},"On Time","Late")))'],
                    ['Proof Link', '', false, null],
                    ['Remarks', '', false, null],
                ],
                'example' => ['', '', '2026-01-03', '', '', '', '', '', '', $name . ' example',
                              '', 'Regional Manager', '', 'Medium', '', '50', '100000', 'Completed',
                              '2026-01-03', '48', '98500', '', '', ''],
            ];
        }

        return self::$headCache = $out;
    }

    /** This unit's media-buying heads, by name. Digital content heads are not media heads. */
    public static function mediaHeads(): array
    {
        try {
            return array_values(array_map(
                static fn(array $t): string => (string)$t['name'],
                array_filter(MasterService::activityTypes(),
                    static fn(array $t): bool => $t['category'] === 'MEDIA')
            ));
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Turn the \u{2192}-style codes written in the definitions above into
     * the real characters (arrow, dash, quotes). Single-quoted PHP keeps
     * them literally, so every template used to arrive reading
     * "Activities \u{2192} Import Excel".
     */
    private static function decode(mixed $v): mixed
    {
        if (is_array($v)) {
            return array_map([self::class, 'decode'], $v);
        }
        if (!is_string($v) || !str_contains($v, '\\u{')) {
            return $v;
        }
        return preg_replace_callback('/\\\\+u\{([0-9A-Fa-f]{2,6})\}/', static fn(array $m): string =>
            mb_chr((int)hexdec($m[1]), 'UTF-8'), $v);
    }

    /** A template by key -- fixed or per-head, codes decoded. */
    private static function template(string $key): ?array
    {
        $t = self::templateRaw($key);

        return $t === null ? null : self::localise(self::decode($t));
    }

    /**
     * The worked example row, in this unit's own words.
     *
     * The examples were written for A1 Polymer: Region "Rajshahi", Unit
     * "AOPL", Workstream "Market Visit". In any other unit the template's
     * own example row came back from the importer as an error -- a region
     * not on the list, another unit's stock set aside, a head that does
     * not exist -- which is the first thing a person sees when they try
     * the template. Each is swapped for a value this unit really has.
     */
    private static function localise(array $t): array
    {
        if (!Sbu::idOrNull() || empty($t['example'])) {
            return $t;
        }

        try {
            $divisions   = MasterService::divisions();
            $territories = MasterService::territories();
            $heads       = MasterService::activityTypes();
        } catch (Throwable $e) {
            return $t;
        }

        $division = null;
        foreach ($divisions as $d) {
            if (empty($d['is_national'])) { $division = $d; break; }
        }
        $division  = $division ?? ($divisions[0] ?? null);
        $territory = null;
        foreach ($territories as $tr) {
            if ($division && (int)$tr['division_id'] === (int)$division['id']) { $territory = $tr; break; }
        }

        $unitWord = [
            'A1POLYMER' => 'AOPL', 'ANCEMENT' => 'ACL', 'ANISPAT' => 'AIL',
            'ANSHEET' => 'ACSL', 'HEADOFFICE' => 'Group',
        ][(string)(Sbu::current()['code'] ?? '')] ?? Sbu::name();

        foreach ($t['columns'] as $i => $c) {
            $heading = rtrim((string)$c[0], ' *');
            $value   = (string)($t['example'][$i] ?? '');

            if ($heading === 'Region' && $value !== '' && $division) {
                $t['example'][$i] = (string)$division['name'];
            } elseif ($heading === 'Region' && $value === '' && !empty($c[2]) && $division) {
                $t['example'][$i] = (string)$division['name'];
            } elseif ($heading === 'Territory / City' && $value !== '') {
                $t['example'][$i] = $territory ? (string)$territory['name'] : '';
            } elseif ($heading === 'Unit' && $value !== '') {
                $t['example'][$i] = $unitWord;
            } elseif ($heading === 'Workstream' && $value !== '' && $heads
                      && !array_filter($heads, fn($h) => strcasecmp((string)$h['name'], $value) === 0)) {
                $t['example'][$i] = (string)$heads[0]['name'];
            }
        }

        return $t;
    }

    private static function templateRaw(string $key): ?array
    {
        if ($key === 'media-buying') {
            $t     = self::TEMPLATES[$key];
            $heads = self::mediaHeads();

            if ($heads) {
                foreach ($t['columns'] as &$c) {
                    if ($c[0] === 'Media Head') {
                        $c[1] = 'One of: ' . implode(', ', $heads) . '. Spelled exactly as on this list.';
                    }
                }
                unset($c);
                /* The worked example uses a head this unit really has. */
                $tv = null;
                foreach ($heads as $h) {
                    if (preg_match('/tv|electronic|atl/i', $h)) { $tv = $h; break; }
                }
                $t['example'][1] = $tv ?? $heads[0];
            }

            return $t;
        }

        if (isset(self::TEMPLATES[$key])) {
            return self::TEMPLATES[$key];
        }

        return self::headTemplates()[$key] ?? null;
    }

    /*
     * Resolve {col:Heading} and {hrow} in a template's formulas.
     *
     * Formulas used to name columns by letter -- B{row}, K{row},
     * Q{row}. That works exactly until a column is added, and then
     * every formula to the right of it quietly points one column off:
     * the sheet still opens, still calculates, and is wrong. Adding
     * Budget Plan and Actual Spend to these templates moves most of
     * them, so the letters are worked out here from the heading
     * instead of being typed in.
     *
     * {hrow} is the heading row, so ROW()-20 does not have to agree by
     * hand with XlsxWriter::ROW_HEADER.
     *
     * An unknown heading throws. A formula pointing at a column that
     * is not there is a bug in this file, and it should stop the
     * download rather than ship a workbook that computes nonsense.
     */
    private static function resolveFormulas(array $columns): array
    {
        $letters = [];

        foreach ($columns as $i => $c) {
            $letters[compare_key((string)$c[0])] = self::columnLetter($i);
        }

        foreach ($columns as $i => $c) {
            if (($c[3] ?? null) === null) {
                continue;
            }

            $columns[$i][3] = preg_replace_callback(
                '/\\{col:([^}]+)\\}/',
                static function (array $m) use ($letters, $c): string {
                    $key = compare_key($m[1]);

                    if (!isset($letters[$key])) {
                        throw new RuntimeException(
                            'Template formula for "' . $c[0] . '" refers to a column called "'
                            . $m[1] . '", which this template does not have.'
                        );
                    }

                    return $letters[$key];
                },
                str_replace('{hrow}', (string)XlsxWriter::ROW_HEADER, (string)$columns[$i][3])
            );
        }

        return $columns;
    }

    /** 0 -> A, 25 -> Z, 26 -> AA. */
    private static function columnLetter(int $index): string
    {
        $out = '';

        for ($n = $index; $n >= 0; $n = intdiv($n, 26) - 1) {
            $out = chr(65 + $n % 26) . $out;
        }

        return $out;
    }

    /**
     * Which templates belong to a given page.
     *
     * A person on the Activities page wants the four sheets that load
     * into Activities, not a list of eight with six that do not apply.
     * Sending them to a separate page to work out which is which is
     * work the software should be doing.
     */
    private const FOR_PAGE = [
        'activities' => ['retail-seminars', 'plumber-seminars', 'digital-content', 'posm-ooh',
                         'media-buying', 'execution-log'],
        'assets'     => ['posm-ooh'],
        'designs'    => ['design-approvals'],
        'budget'     => ['budget', 'annual-targets'],
        'media'      => ['media-buying'],
        'sales'      => ['sales'],
        'gifts'      => ['gift-stock'],
    ];

    public static function forPage(string $page): array
    {
        $keys = self::FOR_PAGE[$page] ?? [];
        $out  = [];

        /* This unit's own heads come first on the Activities page: they
           are what the person is most likely to be filling in. */
        if ($page === 'activities') {
            foreach (self::headTemplates() as $k => $t) {
                $out[] = ['key' => $k, 'title' => $t['title'], 'sheet' => $t['sheet'], 'head' => $t['head']];
            }
        }

        foreach ($keys as $k) {
            if (!self::offered($k)) {
                continue;
            }
            if (isset(self::TEMPLATES[$k])) {
                $out[] = [
                    'key'   => $k,
                    'title' => self::TEMPLATES[$k]['title'],
                    'sheet' => self::TEMPLATES[$k]['sheet'],
                ];
            }
        }

        return $out;
    }

    /**
     * A retail or plumber seminar template in a unit with no such head
     * can only ever fail on upload; that unit's own head templates are
     * the ones to use there.
     */
    private static function offered(string $key): bool
    {
        $word = ['retail-seminars' => 'retail', 'plumber-seminars' => 'plumber'][$key] ?? null;
        if ($word === null) {
            return true;
        }
        try {
            foreach (MasterService::activityTypes() as $h) {
                $n = strtolower((string)$h['name']);
                if (str_contains($n, $word) && str_contains($n, 'seminar')) {
                    return true;
                }
            }
        } catch (Throwable $e) {
            return true;
        }
        return false;
    }

    public static function all(): array
    {
        $out = [];

        foreach (array_keys(self::headTemplates() + self::TEMPLATES) as $key) {
            if (!self::offered($key)) {
                continue;
            }
            $t = self::template($key);
            $out[] = [
                'key'      => $key,
                'title'    => $t['title'],
                'upload'   => $t['upload'],
                'note'     => $t['note'],
                'head'     => $t['head'] ?? null,
                'columns'  => count($t['columns']),
                'required' => count(array_filter($t['columns'], fn(array $c): bool => $c[2])),
            ];
        }

        return $out;
    }

    public static function exists(string $key): bool
    {
        return self::template($key) !== null;
    }

    /**
     * The file itself.
     *
     * Three blocks: a heading line naming where it uploads, the column
     * row, and one example row. Excel opens this directly.
     */
    /** A real workbook: styled headings, sized columns, notes on their own sheet. */
    /**
     * The workbook.
     *
     * Laid out like the tracker's own tabs — banner, section strip,
     * headings, one worked example — so it arrives looking like the
     * file the team already works in.
     */
    public static function xlsx(string $key): string
    {
        $t = self::template($key);

        if ($t === null) {
            throw new InvalidArgumentException("No template called '$key'.");
        }

        /* Each column is [heading, explanation, required]. The flag is
           declared rather than inferred from the wording, so the
           asterisk on the heading and the note on the second sheet can
           never say different things. */
        /* [heading, explanation, required, formula] — passed through
           whole, so a derived column keeps its formula. */
        $columns = self::resolveFormulas(array_map(
            fn(array $c): array => [
                $c[0], $c[1] ?? '', (bool)($c[2] ?? false), $c[3] ?? null,
            ],
            $t['columns']
        ));

        /* The ID column: this file's code in every ID, the row's own number
           written into its formula (so a sort carries it along). */
        $code = self::listCode();
        $example = '';
        foreach ($columns as $i => $c) {
            if ($c[3] !== null && str_contains($c[3], '{code}')) {
                $columns[$i][3] = str_replace('{code}', $code, $c[3]);
                preg_match('/"([A-Z]+)-\{code\}/', $c[3], $m);
                $example = ($m[1] ?? 'ID') . '-' . $code . '-0001';
                $columns[$i][1] = 'Fills itself in as soon as the date beside it is typed, e.g. ' . $example
                    . '. The middle part (' . $code . ') is this file\'s own code, so no other file can have '
                    . 'the same ID, and the ID stays with its row when you sort or filter. Leave it alone: '
                    . 'uploading the file again updates the rows it made, dates included. Add new rows '
                    . 'at the bottom -- every empty row already has its ID waiting.';
            }
        }

        return XlsxWriter::template([
            'list_code'   => $example !== '' ? $code : null,
            'list_example'=> $example,
            'title'       => Sbu::name() . '  ·  ' . $t['title'],
            'upload'      => $t['upload'],
            'upload_line' => 'Upload on:  ' . $t['upload'] . '   ·   ' . $t['note'],
            'section'     => $t['section']
                             . '   Columns marked * are required; shaded ones fill themselves in.'
                             . ($example !== '' ? '   List code ' . $code . ' -- every ID in this file carries it.' : ''),
            'note'        => $t['note'],
            'sheet'       => $t['sheet'],
            'columns'     => $columns,
            'example'     => $t['example'],
        ]);
    }

    /**
     * The same thing as CSV.
     *
     * Kept because a CSV can be opened by anything, and somebody
     * eventually needs to feed a template to a system that is not Excel.
     */
    /**
     * The workbook.
     *
     * Laid out like the tracker's own tabs — banner, section strip,
     * headings, one worked example — so it looks like the file the team
     * already works in rather than a bare export.
     */
    public static function csv(string $key): string
    {
        $t = self::template($key);

        if ($t === null) {
            throw new InvalidArgumentException("No template called '$key'.");
        }

        $handle = fopen('php://temp', 'r+');

        /* Guidance above the table rather than in a separate document,
           because a separate document is the one nobody opens. */
        fputcsv($handle, ['# ' . $t['title']], ',', '"', '');
        fputcsv($handle, ['# Upload on: ' . $t['upload']], ',', '"', '');
        fputcsv($handle, ['# ' . $t['note']], ',', '"', '');
        fputcsv($handle, ['# Delete these four lines and the example row before uploading.'], ',', '"', '');

        fputcsv($handle, array_column($t['columns'], 0), ',', '"', '');
        fputcsv($handle, $t['example'], ',', '"', '');

        /* One line per column, so the meaning of each travels with the
           file instead of living in a chat message. */
        fputcsv($handle, [], ',', '"', '');
        fputcsv($handle, ['# What each column means'], ',', '"', '');

        foreach ($t['columns'] as $col) {
            [$name, $help, $required] = [$col[0], $col[1] ?? '', $col[2] ?? false];
            /* A CSV carries no formulas: the ID is the person's to give. */
            if (($col[3] ?? null) !== null && str_contains((string)$col[3], '{code}')) {
                $help = 'A CSV cannot fill this in. Give every row an ID of its own that no other file uses '
                      . '(the Excel template makes them for you), and keep it when you upload the file again.';
            }
            if ($help !== '' || $required) {
                fputcsv($handle, ['# ' . $name . ($required ? ' (required)' : '')
                                  . ($help !== '' ? ' — ' . $help : '')], ',', '"', '');
            }
        }

        rewind($handle);
        $csv = (string)stream_get_contents($handle);
        fclose($handle);

        /* A BOM, so Excel reads it as UTF-8 and Bengali names in a
           filled-in copy survive the round trip. */
        return "\xEF\xBB\xBF" . $csv;
    }

    public static function filename(string $key, string $extension = 'xlsx'): string
    {
        $t    = self::template($key);
        $slug = $t && isset($t['head'])
            ? strtolower(trim((string)preg_replace('/[^a-z0-9]+/i', '-', (string)$t['head']), '-'))
            : $key;

        return Sbu::prefix() . '-template-' . $slug . '-' . date('Y-m-d')
            . ($extension === 'xlsx' ? '-' . self::listCode() : '') . '.' . $extension;
    }
}
<?php

return [
    'column' => 'Portals',
    'simulation_off' => 'Real sends are OFF: actions run against a simulation until :portal credentials are configured on the server.',
    'portal_id' => ':portal id: :id',
    'unconfirmed' => 'The portal has not confirmed it.',
    'withdraw_help' => 'The listing is deactivated on :portal. The property is kept in the panel unchanged.',
    'actions' => ['publish' => 'Publish on :portal'],
    'filters' => [
        'published' => 'Published on :portal',
        'not_published' => 'Not published on :portal',
        'error' => 'With error on :portal',
    ],
    'bulk' => [
        'send' => 'Send to :portal…',
        'withdraw' => 'Withdraw from :portal…',
        'send_confirm' => 'The :n selected properties will be sent to :portal (create or update). Nothing else is sent.',
        'send_refused' => ':n belong to collaborators who do not allow portals: they will not be sent.',
        'withdraw_confirm' => 'The :n selected properties published on :portal will be withdrawn there. The properties do not change in the panel.',
        'done_send' => ':portal: :n sent',
        'done_withdraw' => ':portal: :n withdrawn',
        'not_done' => ':n could not be processed:',
    ],
    'tab' => [
        'title' => 'Portals',
        'help' => 'Tick the portals where the contract with this collaborator allows publishing their properties (always as CLARTO properties, without their data). None by default: what is not ticked is never sent, not even in a bulk send. The written authorization date is also required.',
        'field' => 'Allowed portals',
        'none' => 'No portal is linked to the panel yet.',
    ],

    'refusals' => [
        'collaborator' => ':name\'s property: :portal is not ticked in the «Portals» tab of their record.',
        'authorization' => ':name\'s property: the collaborator\'s written authorization date is missing.',
    ],
];

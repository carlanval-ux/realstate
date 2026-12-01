<?php

return [
    'action' => 'Notify an interested person',
    'action_help' => 'The collaborator will be told by e-mail and WhatsApp that this person is interested in the property, with their name, phone and e-mail, so they can start the process under the collaboration agreement. It is linked to the person\'s record and kept in the collaborator\'s notices.',
    'lead' => 'Interested person',
    'lead_help' => 'Choose an «Interested» record or create a new one here.',
    'new' => 'Create a new interested person',
    'name' => 'Name',
    'phone' => 'Phone',
    'email' => 'E-mail',
    'note' => 'Note for the collaborator (optional)',
    'note_help' => 'For example, when they can visit or what they are looking for. It goes in the notice.',
    'property' => 'Property',
    'sent' => 'Notice sent to :name (e-mail and WhatsApp).',
    'sent_partial' => 'Notice to :name with issues: :status. It is retried automatically; see their notices.',
    'errors' => [
        'not_assigned' => ':name does not collaborate on this property (assign it first).',
        'no_channel' => ':name has neither e-mail nor WhatsApp on their record.',
        'no_contact' => 'The interested person needs a phone or an e-mail.',
    ],
    'mail' => [
        'subject' => 'CLARTO · Interested buyer for your property :ref',
        'intro' => 'We have someone interested in your property :ref (:place).',
        'your_ref' => 'your reference :ref',
        'data' => 'Interested person:',
        'name' => 'Name: :v',
        'phone' => 'Phone: :v',
        'email' => 'E-mail: :v',
        'note' => 'Note from the CLARTO team: :v',
        'next' => 'Please contact them to start the process under our collaboration agreement, and let us know how it goes by replying to this message.',
    ],
];

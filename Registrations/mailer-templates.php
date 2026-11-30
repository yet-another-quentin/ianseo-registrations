<?php
/*
 * Email templates of the Registrations module, discovered by the Mailer module (Modules/Custom/Mailer) when it is
 * installed. Format: see Mailer/mailer-templates.php. The organiser can customise them per competition.
 * No acknowledgement of a request: it would be read as a confirmation. The archer hears from the organiser when the
 * request is decided (validated, refused) or when a place is offered.
 */
$vars = array(
	'archer.firstName' => array('fr' => 'Prénom de l\'archer', 'en' => 'Archer\'s first name'),
	'archer.lastName' => array('fr' => 'Nom de l\'archer', 'en' => 'Archer\'s last name'),
	'archer.license' => array('fr' => 'Licence', 'en' => 'License'),
	'archer.club' => array('fr' => 'Club', 'en' => 'Club'),
	'category' => array('fr' => 'Arme et catégorie', 'en' => 'Bow type and category'),
	'face' => array('fr' => 'Blason', 'en' => 'Target face'),
	'sessions' => array('fr' => 'Départs (un par ligne)', 'en' => 'Sessions (one per line)'),
	'waitlist' => array('fr' => 'Départs en liste d\'attente (un par ligne)', 'en' => 'Sessions on the waiting list (one per line)'),
	'reference' => array('fr' => 'Référence de la demande', 'en' => 'Request reference'),
	'comment' => array('fr' => 'Message de l\'archer', 'en' => 'Archer\'s message'),
);
$sample = array(
	'archer.firstName' => 'Jean', 'archer.lastName' => 'DUPONT', 'archer.license' => '0123456A', 'archer.club' => 'ARC CESTAS',
	'category' => array('fr' => 'Arc Classique – Senior 2 Homme', 'en' => 'Recurve – Senior 2 Men'),
	'face' => array('fr' => 'Trispot 40 cm', 'en' => 'Triple spot 40 cm'),
	'sessions' => array(
		'fr' => "Départ 1 – Samedi matin – samedi 16 janvier 2027 à 10:00\nDépart 3 – Dimanche matin – dimanche 17 janvier 2027 à 10:00",
		'en' => "Session 1 – Saturday morning – Saturday 16 January 2027 at 10:00\nSession 3 – Sunday morning – Sunday 17 January 2027 at 10:00",
	),
	'waitlist' => array('fr' => 'Départ 2 – Samedi après-midi – samedi 16 janvier 2027 à 15:00', 'en' => 'Session 2 – Saturday afternoon – Saturday 16 January 2027 at 15:00'),
	'reference' => '5350D81E',
	'comment' => array('fr' => 'Je viens avec mon fils, possible d\'être sur la même cible ?', 'en' => 'I come with my son, could we be on the same target?'),
);
$proposalVars = $vars + array(
	'requestedSession' => array('fr' => 'Départ demandé', 'en' => 'Requested session'),
	'proposedSession' => array('fr' => 'Départ proposé', 'en' => 'Proposed session'),
	'deadline' => array('fr' => 'Date limite de réponse', 'en' => 'Answer deadline'),
);
$proposalSample = $sample + array(
	'requestedSession' => array('fr' => 'Départ 1 – Samedi matin – samedi 16 janvier 2027 à 10:00', 'en' => 'Session 1 – Saturday morning – Saturday 16 January 2027 at 10:00'),
	'proposedSession' => array('fr' => 'Départ 2 – Samedi après-midi – samedi 16 janvier 2027 à 15:00', 'en' => 'Session 2 – Saturday afternoon – Saturday 16 January 2027 at 15:00'),
	'deadline' => array('fr' => 'jeudi 7 janvier 2027', 'en' => 'Thursday 7 January 2027'),
);
$details = array(
	'fr' => "- Arme et catégorie : {category}\n{?face}- Blason : {face}\n{/face}- Licence : {archer.license}\n- Référence : {reference}\n\n",
	'en' => "- Bow type and category: {category}\n{?face}- Target face: {face}\n{/face}- License: {archer.license}\n- Reference: {reference}\n\n",
);

return array(
	'registrations.validated' => array(
		'name' => array('fr' => 'Inscription validée', 'en' => 'Registration confirmed'),
		'description' => array(
			'fr' => 'Envoyé à l\'archer quand sa demande est validée et qu\'il apparaît dans les participants d\'IANSEO.',
			'en' => 'Sent to the archer once the request is validated and the archer appears in IANSEO\'s entries.',
		),
		'to' => 'archer',
		'vars' => $vars,
		'sample' => $sample,
		'subject' => array('fr' => 'Inscription validée – {competition.name}', 'en' => 'Registration confirmed – {competition.name}'),
		'body' => array(
			'fr' => "Bonjour {archer.firstName},\n\nVotre inscription à **{competition.name}** est validée.\n\n" . $details['fr']
				. "**Départ(s)**\n{sessions}\n\n{?waitlist}Vous restez en liste d'attente pour :\n{waitlist}\n\n{/waitlist}"
				. "Lieu : {competition.place}\n\nLe placement sur les cibles vous sera communiqué par l'organisateur."
				. "{?competition.contactEmail} Pour toute question : {competition.contactEmail}.{/competition.contactEmail}\n\n"
				. "À bientôt sur le pas de tir,\n{competition.contactName}",
			'en' => "Hello {archer.firstName},\n\nYour registration for **{competition.name}** is confirmed.\n\n" . $details['en']
				. "**Session(s)**\n{sessions}\n\n{?waitlist}You stay on the waiting list for:\n{waitlist}\n\n{/waitlist}"
				. "Venue: {competition.place}\n\nThe organiser will let you know your target assignment."
				. "{?competition.contactEmail} For any question: {competition.contactEmail}.{/competition.contactEmail}\n\n"
				. "See you on the shooting line,\n{competition.contactName}",
		),
	),

	'registrations.promoted' => array(
		'name' => array('fr' => 'Place libérée : inscription validée', 'en' => 'Place freed: registration confirmed'),
		'description' => array(
			'fr' => 'Envoyé à l\'archer inscrit depuis la liste d\'attente, une fois dans les participants (remplace « Inscription validée »).',
			'en' => 'Sent to an archer entered from the waiting list, once in the entries (instead of "Registration confirmed").',
		),
		'to' => 'archer',
		'vars' => $vars,
		'sample' => $sample,
		'subject' => array('fr' => 'Une place s\'est libérée : inscription validée – {competition.name}', 'en' => 'A place was freed: registration confirmed – {competition.name}'),
		'body' => array(
			'fr' => "Bonjour {archer.firstName},\n\nUne place s'est libérée : votre inscription à **{competition.name}** est maintenant validée.\n\n" . $details['fr']
				. "**Départ(s)**\n{sessions}\n\n{?waitlist}Vous restez en liste d'attente pour :\n{waitlist}\n\n{/waitlist}"
				. "Lieu : {competition.place}\n\nSi vous ne pouvez plus venir, merci de prévenir l'organisateur au plus vite pour que la place profite à un autre archer."
				. "{?competition.contactEmail} Contact : {competition.contactEmail}.{/competition.contactEmail}\n\n"
				. "À bientôt sur le pas de tir,\n{competition.contactName}",
			'en' => "Hello {archer.firstName},\n\nA place was freed: your registration for **{competition.name}** is now confirmed.\n\n" . $details['en']
				. "**Session(s)**\n{sessions}\n\n{?waitlist}You stay on the waiting list for:\n{waitlist}\n\n{/waitlist}"
				. "Venue: {competition.place}\n\nIf you can no longer come, please tell the organiser as soon as possible so that another archer gets the place."
				. "{?competition.contactEmail} Contact: {competition.contactEmail}.{/competition.contactEmail}\n\n"
				. "See you on the shooting line,\n{competition.contactName}",
		),
	),

	'registrations.refused' => array(
		'name' => array('fr' => 'Inscription refusée', 'en' => 'Registration refused'),
		'description' => array(
			'fr' => 'Envoyé à l\'archer quand l\'organisateur refuse sa demande (pour un ou plusieurs départs).',
			'en' => 'Sent to the archer when the organiser refuses the request (for one or several sessions).',
		),
		'to' => 'archer',
		'vars' => $vars,
		'sample' => $sample,
		'subject' => array('fr' => 'Demande d\'inscription non retenue – {competition.name}', 'en' => 'Registration request not accepted – {competition.name}'),
		'body' => array(
			'fr' => "Bonjour {archer.firstName},\n\nNous sommes désolés : votre demande d'inscription à **{competition.name}** ({competition.dates}) n'a pas pu être retenue pour le(s) départ(s) suivant(s) :\n{sessions}\n\n"
				. "Référence : {reference}\n\n{?waitlist}Vous restez en liste d'attente pour :\n{waitlist}\n\n{/waitlist}"
				. "{?competition.contactEmail}Pour en savoir plus, répondez à cet email ou écrivez à {competition.contactEmail}.\n\n{/competition.contactEmail}"
				. "Sportivement,\n{competition.contactName}",
			'en' => "Hello {archer.firstName},\n\nWe are sorry: your registration request for **{competition.name}** ({competition.dates}) could not be accepted for the following session(s):\n{sessions}\n\n"
				. "Reference: {reference}\n\n{?waitlist}You stay on the waiting list for:\n{waitlist}\n\n{/waitlist}"
				. "{?competition.contactEmail}To know more, reply to this email or write to {competition.contactEmail}.\n\n{/competition.contactEmail}"
				. "Best regards,\n{competition.contactName}",
		),
	),

	'registrations.proposal' => array(
		'name' => array('fr' => 'Proposition d\'un autre départ', 'en' => 'Another session proposed'),
		'description' => array(
			'fr' => 'Envoyé à un archer dont le départ est complet, pour lui proposer un autre départ jusqu\'à une date de réponse.',
			'en' => 'Sent to an archer whose session is full, to propose another session until an answer date.',
		),
		'to' => 'archer',
		'vars' => $proposalVars,
		'sample' => $proposalSample,
		'subject' => array('fr' => 'Départ complet : proposition d\'un autre départ – {competition.name}', 'en' => 'Full session: another session proposed – {competition.name}'),
		'body' => array(
			'fr' => "Bonjour {archer.firstName},\n\nMerci pour votre demande d'inscription à **{competition.name}** ({competition.dates}). Le départ demandé est complet :\n{requestedSession}\n\n"
				. "Nous pouvons vous proposer ce départ :\n**{proposedSession}**\n\n"
				. "Merci de nous répondre avant le **{deadline}** en répondant à cet email : acceptez-vous ce départ ? Sans réponse de votre part, la place sera proposée à un autre archer.\n\n"
				. $details['fr'] . "Sportivement,\n{competition.contactName}",
			'en' => "Hello {archer.firstName},\n\nThank you for your registration request for **{competition.name}** ({competition.dates}). The requested session is full:\n{requestedSession}\n\n"
				. "We can offer you this session:\n**{proposedSession}**\n\n"
				. "Please answer before **{deadline}** by replying to this email: do you accept this session? Without an answer, the place will be offered to another archer.\n\n"
				. $details['en'] . "Best regards,\n{competition.contactName}",
		),
	),

	'registrations.offer' => array(
		'name' => array('fr' => 'Liste d\'attente : place libérée proposée', 'en' => 'Waiting list: freed place offered'),
		'description' => array(
			'fr' => 'Envoyé à un archer en liste d\'attente quand une place se libère sur son départ, pour savoir s\'il est toujours intéressé.',
			'en' => 'Sent to an archer on the waiting list when a place is freed in their session, to ask whether they are still interested.',
		),
		'to' => 'archer',
		'vars' => $proposalVars,
		'sample' => $proposalSample,
		'subject' => array('fr' => 'Une place s\'est libérée – {competition.name}', 'en' => 'A place is free – {competition.name}'),
		'body' => array(
			'fr' => "Bonjour {archer.firstName},\n\nVous êtes en liste d'attente de **{competition.name}** ({competition.dates}) pour ce départ :\n**{proposedSession}**\n\n"
				. "Une place s'est libérée. Êtes-vous toujours intéressé(e) ? Merci de répondre à cet email avant le **{deadline}**. Sans réponse de votre part, la place sera proposée à l'archer suivant de la liste d'attente.\n\n"
				. $details['fr'] . "Sportivement,\n{competition.contactName}",
			'en' => "Hello {archer.firstName},\n\nYou are on the waiting list of **{competition.name}** ({competition.dates}) for this session:\n**{proposedSession}**\n\n"
				. "A place is now free. Are you still interested? Please reply to this email before **{deadline}**. Without an answer, the place will be offered to the next archer on the waiting list.\n\n"
				. $details['en'] . "Best regards,\n{competition.contactName}",
		),
	),

	'registrations.new' => array(
		'name' => array('fr' => 'Nouvelle demande en ligne (organisateur)', 'en' => 'New online request (organiser)'),
		'description' => array(
			'fr' => 'Envoyé au contact de la compétition à chaque nouvelle demande du formulaire en ligne. Répondre à cet email écrit à l\'archer.',
			'en' => 'Sent to the competition contact for each new request of the online form. Replying to it writes to the archer.',
		),
		'to' => 'organiser',
		'vars' => $vars + array(
			'email' => array('fr' => 'Email de l\'archer', 'en' => 'Archer\'s email'),
			'adminUrl' => array('fr' => 'Lien de la page des inscriptions', 'en' => 'Registrations page link'),
		),
		'sample' => $sample + array('email' => 'jean.dupont@example.org', 'adminUrl' => 'https://ianseo.example.org/Modules/Custom/Registrations/index.php'),
		'subject' => array(
			'fr' => 'Nouvelle demande d\'inscription – {archer.lastName} {archer.firstName} ({category})',
			'en' => 'New registration request – {archer.lastName} {archer.firstName} ({category})',
		),
		'body' => array(
			'fr' => "Une nouvelle demande d'inscription est arrivée pour **{competition.name}**.\n\n"
				. "- Archer : {archer.lastName} {archer.firstName}\n- Club : {archer.club}\n- Email : {email}\n" . $details['fr']
				. "{?sessions}**Départ(s) demandé(s)**\n{sessions}\n\n{/sessions}{?waitlist}**Liste d'attente**\n{waitlist}\n\n{/waitlist}{?comment}**Message de l'archer**\n{comment}\n\n{/comment}"
				. "{?adminUrl}Pour la valider ou la refuser (compétition ouverte dans IANSEO) : {adminUrl}{/adminUrl}",
			'en' => "A new registration request arrived for **{competition.name}**.\n\n"
				. "- Archer: {archer.lastName} {archer.firstName}\n- Club: {archer.club}\n- Email: {email}\n" . $details['en']
				. "{?sessions}**Requested session(s)**\n{sessions}\n\n{/sessions}{?waitlist}**Waiting list**\n{waitlist}\n\n{/waitlist}{?comment}**Archer's message**\n{comment}\n\n{/comment}"
				. "{?adminUrl}To validate or refuse it (with the competition open in IANSEO): {adminUrl}{/adminUrl}",
		),
	),
);

# BULSCA Scorer

Scoring and results for BULSCA lifesaving competitions, including the Digital Judge app that officials use poolside on the day.

## Language

### Competitions

**Event**:
A SERC or speed event in a competition.
_Avoid_: Activity (that's a recorded action)

**Entity**:
A Team or Competitor that takes part in an Event and gets results.
_Avoid_: Participant, entrant

**Objective**:
A part of a SERC with its own marking points, e.g. a casualty, which an Official marks Entities against.
_Avoid_: Judge (for the slot), casualty, position

**Marking point template**:
How a marking point is marked, picked for each one in a SERC: a range of numbers with a step, or a set of labelled choices. Admins look after the list.
_Avoid_: Marking scheme, scale, preset

**Speed record**:
The best Time on record for a speed event. A competition's event copies it when the event is added.
_Avoid_: Best time, record time

**League**:
A grouping of Entities within a competition, e.g. A League or B League. Pools run heats for their assigned Leagues, and SERC tanks are set up by League.
_Avoid_: Bracket

**League Objectives**:
A SERC setting where each League is assigned exactly one Objective, and every Entity is marked against its League's Objective instead of one the Official picks.
_Avoid_: Restricted judges, restricted SERC

**Pool**:
A separate body of water at a competition with its own lane count, where speed heats for its assigned Leagues run with their own heat numbering.
_Avoid_: Tank (that's for SERCs), venue

**Heat**:
A group of Entities racing one speed event together in one Pool. Heat numbers restart in each Pool.
_Avoid_: Race, round

**Tank**:
One of the separate areas where a SERC runs at the same time as others.
_Avoid_: Pool (that's for speed events), station

**Draw**:
An Entity's place in a Tank's running order. A competition has one set of Draws, shared by all its SERCs.
_Avoid_: Heat (that's for speed events), slot

**SERC order**:
The competition's Draws in each Tank, shown publicly on the day with how many SERCs each Team has finished and when the unfinished ones are expected to start.
_Avoid_: Running order, start list

**Estimated start**:
When a Team that hasn't started its SERCs is expected to start in its Tank: after the Teams ahead of it in that Tank's Draws, at the pace that Tank has been running. A Team whose estimate has already passed is "Due now". It's an estimate only.
_Avoid_: Start time (sounds guaranteed)

### Officials

**Official**:
A person added to a competition to judge, time or referee it.
_Avoid_: Judge (when meaning any official), user

**Referee**:
An Official with authority to review DQs and penalties and to make Announcements. A competition can have several.
_Avoid_: Head ref, head judge

**Digital Judge**:
The app Officials sign in to with their own account to judge, time and referee on the day.
_Avoid_: v2, new judge app

**Legacy Digital Judge**:
The older Digital Judge that Officials join with only a PIN and a name. It still works, but it gets no new features.
_Avoid_: v1, classic, old judge app

**Basic account**:
An account made by signing up, or by an Organiser adding an Official. It can enter competitions and use the Digital Judge, but can't use Management.
_Avoid_: Official-only account (its old name), judge-only, judge account

**Full account**:
An account that can use Management as well as the Digital Judge.
_Avoid_: Normal account, main account

**Sign-in QR code**:
A QR code an Admin shows on a user's Admin page. Scanning it signs that phone in to the Digital Judge as the user, once, within 5 minutes. Not available for Admin accounts.
_Avoid_: Magic link, login token (in the UI)

### Organising

**Organiser**:
A person who sets up and runs a competition: its Events, Entities, Officials and results. An Organiser can have limited permissions, e.g. only results, and is still an Organiser.
_Avoid_: Admin, owner, host, helper

**Organisation**:
A club, university or body that runs competitions. Its Organisers can manage all of its competitions.
_Avoid_: Club, team

**Management**:
The signed-in area where Organisers edit their competitions and organisations.
_Avoid_: Admin, dashboard, backend

**Admin**:
A site-wide administrator who runs the site itself (users, speed records), as opposed to an Organiser of one competition.
_Avoid_: Organiser, superuser

**Championship**:
An Organisation's series of competitions between a start and end date. Each competition in it is a Regional, Qualifier or Final; one outside any Championship is Standalone.
_Avoid_: Series, league (that's a grouping of Entities)

**Personal Competition**:
A competition that belongs to no organisation. Anyone signed in can create one, and becomes its first Organiser.
_Avoid_: Owned competition, private competition

**Invite**:
An email asking someone to become an Organiser of a competition or organisation. Accepting it creates their account if they don't have one.
_Avoid_: Sign-up, registration

### Online entries

**Entry form**:
What an Organiser asks for when people enter a competition: who enters, the Questions, prices and dates.
_Avoid_: Registration form, sign-up

**Entry form template**:
An organisation's copy of an Entry form, to start other competitions' from. It's copied in, not linked, like a Scoring template.

**Online entry**:
What an Entrant sends in through an Entry form, on their own or with Helpers. It isn't part of the competition until an Organiser accepts it.
_Avoid_: Submission (that's a DQ or penalty), registration, application

**Entrant**:
The person whose account an Online entry belongs to. They may not compete themselves.
_Avoid_: Competitor, contact, user

**Helper**:
Someone an Entrant has invited to their Online entry. They can change, send and withdraw it, but not manage who's on it. An Entrant can hand an entry over to one, swapping places.
_Avoid_: Collaborator, co-owner, Organiser

**Entry code**:
An optional code of letters and digits an Organiser gives out, e.g. BULSCA123, needed to start an Online entry.
_Avoid_: PIN (that's for signing in), password

**Question**:
Something an Organiser adds to an Entry form beyond names, Leagues and seed times, e.g. a shirt size or a food order.
_Avoid_: Custom field, extra

**Payment**:
An amount an Organiser records as received for an Online entry, accepted or not. The site doesn't take money. It's never edited or deleted, only reversed.
_Avoid_: Transaction

**Payment reference**:
A short random code each Online entry has, for the Entrant to put on a bank transfer so an Organiser can match it.
_Avoid_: Entry code (that's needed to start an entry), entry number

**Refund**:
An amount an Organiser records as given back for an Online entry. It comes off what's been paid, and never more than that. Reversing is for a mistake, not for giving money back.
_Avoid_: Repayment, reversal

### On the day

**Announcement**:
A message from a Referee to every Official on a competition, e.g. "Heat 4 delayed 10 min".
_Avoid_: Broadcast, notice, message

**Withdraw**:
A Referee taking an Announcement back, so it's gone for everyone. Announcements are withdrawn, never edited.
_Avoid_: Delete, retract

**Alert**:
A personal notice to one Official about a DQ or penalty they submitted or need to review.
_Avoid_: Notification

**Pack**:
A printable PDF for one role on the day, e.g. the Chief Timekeeper Pack or a Marshalling Pack.
_Avoid_: Printable, sheet (when meaning the whole document)

**Rough mark sheet**:
A blank table for a judge to rough-mark every Entity against one of a SERC's Objectives, before the marks are entered. Printed per SERC; not a Pack, as it serves a judge rather than a role.
_Avoid_: Raw marking sheet

**Results printout**:
A PDF of the rankings for one Event or Results sheet, for noticeboards, teams and the record. Not a Pack, as it serves no role on the day.
_Avoid_: Pack, sheet (when meaning the PDF), printable

**Standings**:
A Results sheet's final positions and points, without the per-Event breakdown.
_Avoid_: Places

**Breakdown**:
A Results sheet with every Event's points and position beside the totals.
_Avoid_: Detailed

### Results

**Mark**:
The score an Official gives one Entity on one of an Objective's marking points.
_Avoid_: Result, score

**Time**:
A team's recorded time in a speed event.
_Avoid_: Result

**Place**:
A team's position in a heat's order of finish (OOF). Not a final position on a Results sheet or Event.
_Avoid_: OOF (when meaning the value)

**Violation**:
A DQ or penalty given to an Entity in an Event, by its Violation code.
_Avoid_: Infraction, offence

**Violation code**:
One of the kinds of Violation an Organisation's competitions can give, e.g. DQ12 or P3: its number, a description, and for each event what kind of call it is (lane, turn, changeover…).
_Avoid_: Infraction, DQ/penalty type

**Scoring template**:
An Organisation's saved way of scoring an event (its equation, variables, auto penalties and ranking) that a speed event or SERC can start its scoring from. Copied in, not linked: changing a template doesn't change an event already using it.
_Avoid_: Scoring schema, scoring profile (fine in code, not in the UI)

**Results sheet**:
An overall ranking for the whole competition or one League, built from chosen Events, each with a weight, and a Formula.
_Avoid_: Schema, result schema (fine in code, not in the UI)

**Master sheet**:
An overall ranking made by combining several Results sheets, e.g. one overall from each League's sheet.
_Avoid_: Master schema, master results

**Formula**:
How a Results sheet turns each Event's results into points: built-in, an Organisation's saved Formula, or custom.
_Avoid_: Result schema, result adjustment

**Activity**:
Any recorded action someone took on a competition, e.g. generating heats, swapping lanes, entering a Mark or submitting a DQ.
_Avoid_: Event (that's a SERC or speed event), audit, log entry

**History**:
The Activity about Marks, Times and Places: who entered or changed one, and when. Used to settle disputes after results go out.
_Avoid_: Audit trail, timeline, log

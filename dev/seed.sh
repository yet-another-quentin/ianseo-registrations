#!/bin/sh
# Prepares the test IANSEO started by docker-compose.yml: schema and a French indoor competition "TEST26" (FR rules,
# type 6, sub-rule 4: para divisions) with 3 sessions, fictitious licenses and entries.
# - Session 1 holds 2 targets × 4 archers: 6 archers entered in IANSEO, to test full sessions.
# - Licenses: seniors, a compound archer, young archers (60 cm face), an expired license, an old 6-digit license.
# Usage: IANSEO_DIR=/path/to/ianseo-copy ./seed.sh   (from the dev/ folder, containers running)
set -e
: "${IANSEO_DIR:?copy of the IANSEO sources}"
cd "$(dirname "$0")"
URL=${URL:-http://localhost:8092}
sql() { docker compose exec -T db mariadb -uianseo -pianseo ianseo "$@"; }

if [ ! -f "$IANSEO_DIR/Common/config.inc.php" ]; then
  cat > "$IANSEO_DIR/Common/config.inc.php" <<'PHP'
<?php
$CFG->W_HOST = 'db';
$CFG->W_USER = 'ianseo';
$CFG->W_PASS = 'ianseo';
$CFG->R_HOST = 'db';
$CFG->R_USER = 'ianseo';
$CFG->R_PASS = 'ianseo';
$CFG->DB_NAME = 'ianseo';
$CFG->ROOT_DIR = '/';
PHP
fi

until sql -e 'select 1' >/dev/null 2>&1; do sleep 1; done
if ! sql -e 'show tables like "Tournament"' | grep -q Tournament; then
  sql < "$IANSEO_DIR/Install/install.sql"
fi

# IANSEO upgrades its schema when its home page is first opened
curl -s -o /dev/null "$URL/"

if ! sql -N -e "select count(*) from Tournament where ToCode='TEST26'" | grep -q '^[1-9]'; then
  jar=$(mktemp)
  curl -s -c "$jar" -b "$jar" -o /dev/null "$URL/Tournament/index.php?New=1"
  curl -s -c "$jar" -b "$jar" -o /dev/null "$URL/Tournament/index.php?New=1" \
    --data-urlencode 'Command=SAVE' --data-urlencode 'd_ToCode=TEST26' --data-urlencode 'd_ToName=Tir salle Cestas (test)' \
    --data-urlencode 'd_ToCommitee=0333333' --data-urlencode 'd_ToComDescr=Archers de Cestas' --data-urlencode 'd_ToWhere=Cestas' \
    --data-urlencode 'd_Rule=FR' --data-urlencode 'd_ToType=6' --data-urlencode 'd_SubRule=4' --data-urlencode 'd_ToCountry=FRA' \
    --data-urlencode 'd_ToTimeZone=+01:00' --data-urlencode 'd_ToIocCode=FRA' \
    --data-urlencode 'xx_ToWhenFromYear=2027' --data-urlencode 'xx_ToWhenFromMonth=1' --data-urlencode 'xx_ToWhenFromDay=16' \
    --data-urlencode 'xx_ToWhenToYear=2027' --data-urlencode 'xx_ToWhenToMonth=1' --data-urlencode 'xx_ToWhenToDay=17'
  rm -f "$jar"
fi

sql <<'SQL'
set @t = (select max(ToId) from Tournament where ToCode='TEST26');
update Tournament set ToIocCode='FRA', ToNumSession=3 where ToId=@t;
delete from Session where SesTournament=@t;
insert into Session (SesTournament,SesOrder,SesType,SesName,SesTar4Session,SesAth4Target,SesFirstTarget,SesStatus,SesDtStart,SesDtEnd,SesOdfCode,SesOdfPeriod,SesOdfVenue,SesOdfLocation,SesLocation) values
 (@t,1,'Q','Samedi matin',2,4,1,'','2027-01-16 10:00','2027-01-16 13:00','','','','',''),
 (@t,2,'Q','Samedi après-midi',10,4,1,'','2027-01-16 15:00','2027-01-16 18:00','','','','',''),
 (@t,3,'Q','Dimanche matin',10,4,1,'','2027-01-17 10:00','2027-01-17 13:00','','','','','');

delete from LookUpEntries where LueIocCode='FRA' and LueCode like '09%';
delete from LookUpEntries where LueIocCode='FRA' and LueCode in ('123456A');
insert into LookUpEntries (LueCode,LueIocCode,LueFamilyName,LueName,LueSex,LueClassified,LueCtrlCode,LueCountry,LueCoDescr,LueCoShort,LueCountry2,LueCoDescr2,LueCoShort2,LueCountry3,LueCoDescr3,LueCoShort3,LueDivision,LueClass,LueSubClass,LueStatus,LueStatusValidUntil,LueDefault,LueNameOrder) values
 ('0900001A','FRA','DUPONT','Jean',0,0,'1985-03-12','0333001','Archers de Cestas','ARC CESTAS','','','','','','','CL','S1H','',0,'2027-08-31',1,0),
 ('0900002B','FRA','MARTIN','Élodie',1,0,'1992-02-01','0333002','Archers de Pessac','ARC PESSAC','','','','','','','CO','S1F','',0,'2027-08-31',1,0),
 ('0900003C','FRA','ROUX','Marc',0,0,'1970-05-05','0333003','Club Z','CLUB Z','','','','','','','CL','S2H','',0,'2027-08-31',1,0),
 ('0900004D','FRA','PETIT','Léa',1,0,'2016-04-04','0333001','Archers de Cestas','ARC CESTAS','','','','','','','CL','U11F','',0,'2027-08-31',1,0),
 ('0900005E','FRA','LEROY','Hugo',0,0,'2014-09-09','0333002','Archers de Pessac','ARC PESSAC','','','','','','','CL','U13H','',0,'2027-08-31',1,0),
 ('0900006F','FRA','EXPIRE','Anne',1,0,'1980-01-01','0333004','Club X','CLUB X','','','','','','','CL','S2F','',0,'2026-09-01',1,0),
 ('0900007G','FRA','DURAND','Paul',0,0,'1960-01-01','0333005','Club Durand','CLUB D','','','','','','','BB','S3H','',0,'2027-08-31',1,0),
 ('0900008H','FRA','BERNARD','Chloé',1,0,'1995-06-06','0333001','Archers de Cestas','ARC CESTAS','','','','','','','CO','S1F','',0,'2027-08-31',1,0),
 ('0900009J','FRA','THOMAS','Lucas',0,0,'1999-07-07','0333003','Club Z','CLUB Z','','','','','','','CL','S1H','',0,'2027-08-31',1,0),
 ('0900010K','FRA','GARNIER','Sophie',1,0,'1988-08-08','0333005','Club Durand','CLUB D','','','','','','','CL','S2F','',0,'2027-08-31',1,0),
 ('123456A','FRA','ANCIEN','Format',0,0,'1975-01-01','0333004','Club X','CLUB X','','','','','','','CL','S2H','',0,'2027-08-31',1,0);

-- 6 archers entered by hand in IANSEO in session 1 (2 targets × 4 = 8 places)
delete from Qualifications where QuId in (select EnId from Entries where EnTournament=@t);
delete from Entries where EnTournament=@t;
set @n = 0;
SQL

entry() {   # session division class code
  echo "insert into Entries (EnTournament,EnCode,EnIocCode,EnName,EnFirstName,EnDivision,EnClass,EnAgeClass,EnAthlete,EnStatus,EnIndClEvent,EnTeamClEvent,EnIndFEvent,EnTeamFEvent,EnTargetFace,EnTimestamp)
    values (@t,'$4','FRA','MAIN',concat('Archer ','$4'),'$2','$3','$3',1,0,1,1,1,1,
      ifnull((select TfId from TargetFaces where TfTournament=@t and TfDefault='1' and concat('$2','$3') like TfClasses order by TfId limit 1),0),now());"
  echo "insert into Qualifications (QuId,QuSession) values (last_insert_id(),$1);"
}
{
  echo "set @t = (select max(ToId) from Tournament where ToCode='TEST26');"
  entry 1 CL S1H 0800001A
  entry 1 CL S1H 0800002B
  entry 1 CL S2H 0800003C
  entry 1 CO S1H 0800004D
  entry 1 CO S2H 0800005E
  entry 1 BB S1F 0800006F
} | sql

sql <<'SQL'
-- Mailer SMTP settings → Mailpit (only used with MAILER_DIR), stored like ml_param_set() does: serialized JSON string.
-- Run the test from Mailer's page once to enable the emails. insert ignore: a configuration already set is kept.
set @j = '{"host":"mailpit","port":1025,"security":"","user":"","password":"","fromEmail":"ianseo@example.org","fromName":"IANSEO (test)","tested":""}';
insert ignore into ModulesParameters (MpModule, MpParameter, MpTournament, MpValue)
  values ('Mailer', 'smtp', 0, concat('s:', length(@j), ':"', @j, '";'));
select ToId, ToCode, ToType, ToNumDist from Tournament where ToCode='TEST26';
select TdClasses, Td1, Td2 from TournamentDistances td join Tournament t on TdTournament=ToId and TdType=ToType where ToCode='TEST26';
select TfId, TfName, TfClasses, TfRegExp, TfDefault, TfT1, TfW1 from TargetFaces tf join Tournament t on TfTournament=ToId where ToCode='TEST26';
SQL

echo "Admin: $URL/  (open TEST26, then Participants › Registrations)"

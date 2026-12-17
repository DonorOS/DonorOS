<?php

declare(strict_types=1);

namespace App\Services\Benchmark;

/**
 * The words synthetic records are made of: common names, streets, and
 * towns, put together at random. None is anyone's record.
 */
final class SyntheticVocabulary
{
    public const array FIRST_NAMES = [
        'Aaron', 'Abigail', 'Adam', 'Adrian', 'Aisha', 'Alan', 'Alice', 'Amara', 'Amelia', 'Andre',
        'Angela', 'Anita', 'Anna', 'Arjun', 'Ava', 'Beatriz', 'Benjamin', 'Bianca', 'Brian', 'Caleb',
        'Camila', 'Carlos', 'Carmen', 'Catherine', 'Chen', 'Chloe', 'Christopher', 'Claire', 'Daniel', 'David',
        'Deborah', 'Diego', 'Dmitri', 'Elena', 'Eli', 'Elijah', 'Elizabeth', 'Emily', 'Emma', 'Esther',
        'Ethan', 'Fatima', 'Felix', 'Fiona', 'Gabriel', 'Grace', 'Hannah', 'Hassan', 'Helen', 'Henry',
        'Hiro', 'Imani', 'Isaac', 'Isabel', 'Ivan', 'Jack', 'James', 'Jasmine', 'Javier', 'Jennifer',
        'Joan', 'John', 'Jonah', 'Joseph', 'Julia', 'Kai', 'Karen', 'Kenji', 'Laila', 'Laura',
        'Leah', 'Leon', 'Liam', 'Linda', 'Lucas', 'Lucy', 'Luis', 'Maria', 'Mark', 'Marta',
        'Mason', 'Maya', 'Mei', 'Michael', 'Miguel', 'Mira', 'Mohammed', 'Nadia', 'Naomi', 'Nathan',
        'Nia', 'Nina', 'Noah', 'Olivia', 'Omar', 'Oscar', 'Paul', 'Priya', 'Rachel', 'Rafael',
        'Rebecca', 'Robert', 'Rosa', 'Ruth', 'Samuel', 'Sara', 'Sean', 'Sofia', 'Stephen', 'Susan',
        'Tara', 'Thomas', 'Uma', 'Victor', 'Vivian', 'Walter', 'Wei', 'William', 'Yara', 'Zoe',
    ];

    public const array LAST_NAMES = [
        'Abbott', 'Adams', 'Ahmed', 'Alvarez', 'Anderson', 'Baker', 'Banks', 'Barnes', 'Bell', 'Bennett',
        'Bishop', 'Blake', 'Brooks', 'Brown', 'Bryant', 'Burke', 'Butler', 'Campbell', 'Carter', 'Castillo',
        'Chang', 'Chavez', 'Clark', 'Cole', 'Collins', 'Cook', 'Cooper', 'Cruz', 'Daniels', 'Davis',
        'Diaz', 'Dixon', 'Doyle', 'Duncan', 'Edwards', 'Ellis', 'Evans', 'Fernandez', 'Fischer', 'Fleming',
        'Flores', 'Ford', 'Foster', 'Fox', 'Garcia', 'Gardner', 'Gibson', 'Gomez', 'Gonzalez', 'Gordon',
        'Graham', 'Grant', 'Gray', 'Green', 'Griffin', 'Gupta', 'Hall', 'Hamilton', 'Hansen', 'Harper',
        'Harris', 'Hayes', 'Henderson', 'Hernandez', 'Hill', 'Hoffman', 'Holland', 'Howard', 'Hughes', 'Hunt',
        'Ito', 'Jackson', 'James', 'Jenkins', 'Jensen', 'Johnson', 'Jones', 'Jordan', 'Kang', 'Kaur',
        'Keller', 'Kelly', 'Kennedy', 'Khan', 'Kim', 'King', 'Klein', 'Knight', 'Kowalski', 'Kumar',
        'Lambert', 'Lane', 'Larsen', 'Lee', 'Lewis', 'Li', 'Lin', 'Long', 'Lopez', 'Martin',
        'Martinez', 'Mason', 'Matthews', 'Mendoza', 'Meyer', 'Miller', 'Mills', 'Mitchell', 'Moore', 'Morales',
        'Morgan', 'Morris', 'Murphy', 'Murray', 'Nakamura', 'Nelson', 'Nguyen', 'Novak', 'Okafor', 'Olsen',
        'Ortiz', 'Owens', 'Palmer', 'Park', 'Parker', 'Patel', 'Perez', 'Perry', 'Peters', 'Phillips',
        'Pierce', 'Porter', 'Powell', 'Price', 'Quinn', 'Ramirez', 'Ramos', 'Reed', 'Reyes', 'Reynolds',
        'Rice', 'Richards', 'Rivera', 'Roberts', 'Robinson', 'Rodriguez', 'Rogers', 'Romero', 'Ross', 'Russell',
        'Sanchez', 'Sanders', 'Santos', 'Schmidt', 'Scott', 'Shah', 'Shaw', 'Silva', 'Simmons', 'Singh',
        'Smith', 'Snyder', 'Stewart', 'Stone', 'Sullivan', 'Suzuki', 'Tanaka', 'Taylor', 'Thomas', 'Thompson',
        'Torres', 'Tran', 'Tucker', 'Turner', 'Vargas', 'Vasquez', 'Wagner', 'Walker', 'Wallace', 'Wang',
        'Ward', 'Warren', 'Washington', 'Watson', 'Weber', 'Wells', 'West', 'White', 'Williams', 'Wilson',
        'Wong', 'Wood', 'Wright', 'Wu', 'Yamamoto', 'Yang', 'Young', 'Zhang', 'Zimmerman', 'Zubiri',
    ];

    /**
     * Towns for synthetic addresses: a name, its state, the first postal
     * code of its range, and its area code.
     *
     * @var list<array{string, string, int, int}>
     */
    public const array PLACES = [
        ['Alder Falls', 'OR', 97010, 503], ['Ashby Grove', 'GA', 30110, 470], ['Bayview Heights', 'CA', 94010, 650],
        ['Birch Hollow', 'VT', 5030, 802], ['Brightwater', 'FL', 32010, 386], ['Cedar Bluff', 'TX', 75010, 214],
        ['Clearbrook', 'WA', 98010, 425], ['Copper Ridge', 'CO', 80410, 303], ['Crestmoor', 'PA', 19010, 610],
        ['Dunmore Point', 'ME', 4010, 207], ['East Fenwick', 'NJ', 7010, 201], ['Elm Crossing', 'OH', 43010, 614],
        ['Fairhaven', 'MA', 1710, 508], ['Fox Run', 'NC', 27010, 336], ['Glenmere', 'NY', 12010, 518],
        ['Granite Springs', 'NH', 3010, 603], ['Harbor Mills', 'MD', 21010, 410], ['Hartwell', 'IN', 46010, 317],
        ['Hazel Park', 'MI', 48010, 248], ['Highland Ferry', 'KY', 40010, 502], ['Iron Gate', 'MN', 55010, 651],
        ['Juniper Flats', 'AZ', 85010, 480], ['Kestrel Bay', 'SC', 29010, 803], ['Lakemont', 'WI', 53010, 262],
        ['Larkspur Valley', 'UT', 84010, 801], ['Linden Cove', 'VA', 22010, 703], ['Maple Terrace', 'IL', 60010, 847],
        ['Meadowbrook', 'MO', 63010, 636], ['Millbrook', 'CT', 6010, 860], ['Northfield Commons', 'IA', 50010, 515],
        ['Oak Harbor', 'LA', 70010, 504], ['Old Orchard', 'TN', 37010, 615], ['Pine Landing', 'AL', 35010, 205],
        ['Prairie Rose', 'KS', 66010, 913], ['Quarry Hill', 'RI', 2810, 401], ['Red Cedar', 'NE', 68010, 402],
        ['Ridgeway', 'NM', 87010, 505], ['River Bend', 'ID', 83210, 208], ['Rosewood', 'NV', 89010, 702],
        ['Saltmarsh', 'DE', 19930, 302], ['Silver Lake', 'MT', 59010, 406], ['Southport', 'MS', 38610, 662],
        ['Spring Hollow', 'AR', 72010, 501], ['Stillwater Glen', 'OK', 73010, 405], ['Summit View', 'WV', 25010, 304],
        ['Thornbury', 'ND', 58010, 701], ['Timber Creek', 'SD', 57010, 605], ['Union Square', 'HI', 96710, 808],
        ['Valley Crest', 'WY', 82010, 307], ['Willow Bend', 'AK', 99510, 907],
    ];

    public const array STREETS = [
        'Ash', 'Aspen', 'Bay', 'Birch', 'Bluebell', 'Briar', 'Brook', 'Canal', 'Cedar', 'Center',
        'Cherry', 'Church', 'Cliff', 'Clover', 'College', 'Cottage', 'Creek', 'Dogwood', 'Elm', 'Fern',
        'Field', 'Forest', 'Garden', 'Glen', 'Granite', 'Grove', 'Harbor', 'Hawthorn', 'Heather', 'Hickory',
        'High', 'Hill', 'Holly', 'Juniper', 'Lake', 'Laurel', 'Linden', 'Locust', 'Magnolia', 'Main',
        'Maple', 'Market', 'Meadow', 'Mill', 'Oak', 'Orchard', 'Park', 'Pine', 'Pleasant', 'Poplar',
        'Prospect', 'Quarry', 'Ridge', 'River', 'Rose', 'School', 'Spring', 'Spruce', 'Summit', 'Sunset',
        'Sycamore', 'Union', 'Valley', 'Vine', 'Walnut', 'Washington', 'Water', 'Willow', 'Winter', 'Woodland',
    ];

    public const array STREET_SUFFIXES = ['Street', 'Avenue', 'Road', 'Lane', 'Drive', 'Court', 'Way', 'Place', 'Boulevard', 'Terrace'];

    public const array ORGANIZATION_PATTERNS = [
        '%s Family Foundation', '%s Community Fund', '%s Hardware', '%s Dental Group', '%s & Sons Builders',
        '%s Rotary Club', '%s Credit Union', '%s Law Office', '%s Bakery', '%s Garden Club',
    ];

    public const array FUNDS = [
        ['Scholarship Fund', 'BM-SCH', 'restricted'], ['Youth Programs', 'BM-YTH', 'restricted'],
        ['Food Pantry', 'BM-FOOD', 'restricted'], ['Capital Campaign', 'BM-CAP', 'restricted'],
        ['Endowment', 'BM-END', 'restricted'], ['Arts Program', 'BM-ART', 'restricted'],
        ['Senior Services', 'BM-SEN', 'restricted'], ['Emergency Relief', 'BM-ER', 'unrestricted'],
        ['Library Fund', 'BM-LIB', 'restricted'], ['Health Clinic', 'BM-CLN', 'restricted'],
    ];

    public const array NOTE_SUBJECTS = [
        'Thank-you call', 'Event follow-up', 'Visit to the program', 'Annual report sent', 'Question about a receipt',
        'Interested in volunteering', 'Planned giving conversation', 'Birthday card', 'Board introduction', 'Survey reply',
    ];

    public const array NOTE_BODIES = [
        'Spoke briefly and thanked them for their support this year.',
        'Asked about the scholarship program and how students are chosen.',
        'Would like to hear about volunteer days in the spring.',
        'Mentioned a matching gift program at work.',
        'Prefers to be contacted by email.',
        'Attended the open house and toured the new rooms.',
    ];

    public const array TASK_SUBJECTS = [
        'Call to thank for a first gift', 'Send the year-end letter', 'Invite to the spring event',
        'Follow up on a pledge', 'Update the mailing address', 'Ask about a matching gift',
    ];
}

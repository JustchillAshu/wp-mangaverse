/*
 * Stories for the demo importer. All series are original to this project.
 * Panel format: "scene time|Cast:mood,Cast:mood|Speaker: line" (N = caption box).
 */
export default [
  {
    slug: 'ember-court', title: 'Ember Court', scene: 'palace', type: 'Manhwa', status: 'Ongoing',
    author: 'Han Seori', artist: 'Studio Marrow', genres: ['Fantasy', 'Romance', 'Drama'], tags: ['Royalty', 'Magic', 'Slow burn'],
    excerpt: 'Every fire in the winter palace is dying. Only a stove-lighter from the kitchens can keep one burning, and the prince wants to know why.',
    synopsis: ['Sena has lit the palace stoves since she was nine. She knows which chimneys sulk, which logs lie, and that she must never let anyone see how the flames lean toward her hands.', 'Then the great hearth goes out in the middle of the winter feast, and Prince Ilhan, who has not felt warmth in seven years, notices that he is no longer cold when she walks by.'],
    font: 'Georgia', accent: '#ffb347', tagline: 'Some fires remember who lit them.',
    cast: { S: { hair: 'bun', hc: '#5b2a1e', top: '#a8442c', skin: '#f6d0b1' }, I: { hair: 'short', hc: '#20242f', top: '#31406b', skin: '#f3d9c4', trim: '#d9b45b' } },
    chapters: [
      ['The Stove-Lighter', ['a night||N: The winter palace has four hundred hearths.', 'b night|S:flat|S: And I light every one of them.', 'b night|S:happy|S: Good morning, old stove. Please behave.', 'b night|S:shock|N: That night, they all went out at once.', 'a night|I:flat|I: Who was the last to touch the great hearth?', 'b night|S:sad,I:flat|S: ...I was, Your Highness.']],
      ['Seven Cold Years', ['a night|I:sad|N: Prince Ilhan had not felt warmth in seven years.', 'b night|I:flat|I: Hold out your hands.', 'b night|S:shock|S: Is this a punishment?', 'b night|I:shock|I: No. I think it is the opposite.', 'b night|S:flat,I:shock|I: I can feel that. How can I feel that?', 'a night|S:sad|S: Please don’t tell anyone.']],
      ['A Room Without Smoke', ['a dusk|I:flat|I: You will tend my rooms from now on.', 'b dusk|S:flat|S: I tend all the rooms.', 'b dusk|I:happy|I: Then I will walk with you.', 'b night|S:happy,I:happy|S: Princes don’t carry coal.', 'b night|I:happy|I: This one does. Badly.', 'a night||N: By midnight the east wing was warm again.']],
      ['What the Hearth Keeps', ['b night|S:flat|S: The ashes here are arranged like letters.', 'b night|I:shock|I: That is my mother’s handwriting.', 'b night|S:sad|S: It says: do not let it sleep.', 'a night|I:sad|I: She died the winter I went cold.', 'b night|S:flat|S: Then she left the fire to you.', 'b night|S:shock,I:shock|N: Beneath the stones, something breathed in.']],
      ['The Feast of Lamps', ['a dusk||N: The court gathered to choose a new fire.', 'a dusk|I:flat|I: We already have one.', 'b dusk|S:shock|S: You can’t say that in front of everyone!', 'b dusk|I:happy|I: I just did.', 'b night|S:happy,I:happy|S: Then stand close. It’s going to be bright.', 'a night||N: Four hundred hearths lit themselves.']],
    ],
  },
  {
    slug: 'rooftop-signal', title: 'Rooftop Signal', scene: 'city', type: 'Manga', status: 'Ongoing',
    author: 'Mori Takane', artist: 'Mori Takane', genres: ['Sci-Fi', 'Mystery', 'Thriller'], tags: ['Time travel', 'City life', 'Radio'],
    excerpt: 'Aki repairs old radios on the roof of her apartment block. One of them has started playing tomorrow’s news.',
    synopsis: ['The set is older than the building and it should not work at all. But every night at 11:42 a voice named Juno reads the headlines, and every morning the headlines are true.', 'When Juno reads out Aki’s own address, she has twenty-four hours to work out who is broadcasting, and why they sound so much like her.'],
    font: 'Trebuchet MS', accent: '#5ef0d0', tagline: 'Tonight’s broadcast is from tomorrow.',
    cast: { A: { hair: 'bob', hc: '#2b3a67', top: '#e0a526', skin: '#fbdcc3' }, R: { hair: 'spiky', hc: '#6b3f2a', top: '#3f7d6e', skin: '#d9a377' }, J: { kind: 'radio' } },
    chapters: [
      ['11:42 PM', ['a night||N: Nobody comes up to the roof anymore.', 'b night|A:happy|A: Which is why it’s the best workshop in the city.', 'b night|J|J: ...rain by noon, and the Line 4 train stops at 8:15...', 'b night|A:flat|A: Weird. There’s no storm in the forecast.', 'a day|A:shock|N: The next day it rained at noon.', 'b day|A:shock|A: And the train stopped at 8:15.']],
      ['A Voice Called Juno', ['b night|A:flat|A: Okay, radio. Who are you?', 'b night|J|J: This is Juno. You’re early tonight, Aki.', 'b night|A:shock|A: You can hear me?', 'b night|J|J: I can remember you. It isn’t the same thing.', 'a night|R:flat|R: Aki? Who are you talking to?', 'b night|A:flat,R:shock|A: Ren, I need you to sit down.']],
      ['Correct Predictions', ['a day|R:shock|R: Six out of six. That’s not luck.', 'b day|A:flat|A: She only gets the news. Never the weather after midnight.', 'b dusk|R:flat|R: Maybe there isn’t an after midnight.', 'b night|A:sad|A: Don’t say that.', 'b night|J|J: Tomorrow: a fire at 19 Kestrel Street.', 'b night|A:shock,R:shock|R: That’s this building.']],
      ['Nineteen Kestrel Street', ['a day||N: Fourteen hours left.', 'b day|A:flat|A: Check every wire. Every single floor.', 'b dusk|R:sad|R: Nothing. The building’s fine.', 'b dusk|A:shock|A: Then it starts up here.', 'b night|J|J: I’m sorry. I tried to say it sooner.', 'b night|A:sad|A: Juno... how do you know my handwriting?']],
      ['The Other End', ['b night|J|J: Because it’s mine.', 'b night|A:shock|A: You’re me.', 'b night|J|J: From the night the set caught fire. Unplug it, Aki.', 'b night|A:sad|A: Then I’ll never hear from you again.', 'b night|R:sad,A:flat|A: Goodnight, Juno.', 'a day|A:happy|N: At 11:43, for the first time, it was tomorrow.']],
    ],
  },
  {
    slug: 'tidebound', title: 'Tidebound', scene: 'sea', type: 'Manhua', status: 'Completed',
    author: 'Lin Yue', artist: 'Bao Works', genres: ['Adventure', 'Fantasy', 'Comedy'], tags: ['Pirates', 'Found family', 'Treasure'],
    excerpt: 'Captain Mei has a map that redraws itself with every tide, a crew of one, and a debt due on Friday.',
    synopsis: ['The Patient Heron is the smallest ship in the harbour and the only one whose captain follows a map that changes its mind. Nobody will sail with her except Bo, who stowed away by accident.', 'Together they chase an island that exists for one hour a day, with half the harbour chasing them.'],
    font: 'Verdana', accent: '#ffe27a', tagline: 'The map changes. The debt does not.',
    cast: { M: { hair: 'tail', hc: '#17181f', top: '#c0392b', skin: '#eec39a', trim: '#f4d58d' }, B: { hair: 'spiky', hc: '#c47a32', top: '#5fa8d3', skin: '#f8d9bd' } },
    chapters: [
      ['The Patient Heron', ['a day||N: Harbour fee: forty silver. Due Friday.', 'b day|M:flat|M: I have eleven silver and a very good map.', 'b day|B:shock|B: The map just moved.', 'b day|M:shock|M: Who are you, and why are you in my barrel?', 'b day|B:sad|B: I was hiding from the other boat. This is the wrong barrel.', 'a day|M:happy,B:shock|M: Congratulations. You’re crew.']],
      ['High Tide, Wrong Way', ['a day|B:flat|B: North was over there a minute ago.', 'b day|M:happy|M: The map redraws at high tide. You get used to it.', 'b day|B:flat|B: Have you gotten used to it?', 'b day|M:flat|M: No.', 'a dusk|B:shock|B: Captain, there are nine ships behind us.', 'a dusk|M:happy|M: Wonderful. That means we’re right.']],
      ['Nine Ships', ['a dusk||N: Everyone in the harbour was owed money.', 'b dusk|M:flat|M: Throw something heavy overboard.', 'b dusk|B:flat|B: The anchor?', 'b dusk|M:shock|M: Not the anchor! Why did you throw the anchor?', 'b night|B:happy|B: We’re going much faster now.', 'a night|M:happy,B:happy|M: ...Huh.']],
      ['The Hour Island', ['a day||N: It rose at dawn, exactly on time.', 'b day|B:shock|B: It’s real. It’s actually real.', 'b day|M:flat|M: One hour. Then it goes back under.', 'b day|B:happy|B: There’s a chest! Captain, there’s a chest!', 'b day|M:shock|M: It’s full of maps.', 'b day|B:shock,M:sad|B: Every one of them is moving.']],
      ['Friday', ['a day||N: They sold one map to each of the nine ships.', 'b day|M:happy|M: Forty silver. Paid in full.', 'b day|B:happy|B: And three hundred left over.', 'b dusk|M:flat|M: You could buy passage home with your half.', 'b dusk|B:happy|B: I threw away your anchor. I should probably stay.', 'a dusk|M:happy,B:happy|M: Then set a course. Any course.']],
    ],
  },
  {
    slug: 'the-second-bell', title: 'The Second Bell', scene: 'school', type: 'Webcomic', status: 'Ongoing',
    author: 'Priya Nair', artist: 'Tomás Rey', genres: ['Slice of Life', 'School', 'Supernatural'], tags: ['Friendship', 'Cosy', 'Ghosts'],
    excerpt: 'At Hillcrest, the first bell is for everyone. The second bell is only heard by students who are late, and it opens a different door.',
    synopsis: ['Nila has been late forty-one days in a row. On the forty-second she hears a bell nobody else can hear and finds a classroom that is not on any map of the school.', 'Inside is Theo, who has been waiting for the lesson to start since 1987.'],
    font: 'Comic Sans MS', accent: '#ff8fa3', tagline: 'Being late has its advantages.',
    cast: { N: { hair: 'long', hc: '#2a1a1f', top: '#5b7db1', skin: '#b97a56', trim: '#fff' }, T: { hair: 'short', hc: '#9aa7b8', top: '#8d99ae', skin: '#e6ebf2', trim: '#fff' } },
    cap: 'C',
    chapters: [
      ['Forty-Two Days Late', ['a day|N:shock|N: Not again, not again, not again!', 'a day||C: The first bell rang at 8:00.', 'b day|N:sad|N: Forty-two days. That has to be a record.', 'b day|N:flat|C: Then, very quietly, a second bell.', 'b day|N:shock|N: There was never a door here.', 'b dusk|T:happy|T: Oh, good. Is it starting?']],
      ['Room 0', ['b dusk|T:flat|T: I’m Theo. I’ve been saving you a seat.', 'b dusk|N:flat|N: Since when?', 'b dusk|T:happy|T: September. What year is it now?', 'b dusk|N:shock|N: Theo... who is the president?', 'b dusk|T:flat,N:shock|T: Is that going to be on the test?', 'a dusk||C: Nila decided not to tell him yet.']],
      ['Homework From 1987', ['b dusk|N:happy|N: I brought you a sandwich. Can you eat?', 'b dusk|T:sad|T: I can hold it. It’s still nice.', 'b dusk|N:flat|N: What’s the last thing you remember?', 'b dusk|T:flat|T: Running. I was late for something important.', 'a day|N:flat|C: She looked through every yearbook in the library.', 'b day|N:shock|N: There you are.']],
      ['The Boy in the Yearbook', ['b day|N:sad|N: Theo Marsh. Played the piano. Missed the recital.', 'b dusk|T:sad|T: That was it. That was the important thing.', 'b dusk|N:flat|N: Do you still know the song?', 'b dusk|T:shock|T: There’s no one left to hear it.', 'b dusk|N:happy,T:shock|N: I’m extremely good at showing up late.', 'a dusk||C: The music room has been empty for years.']],
      ['Recital', ['b dusk|T:flat|T: I might make mistakes.', 'b dusk|N:happy|N: I’ve been wrong forty-six days in a row.', 'a dusk||C: The whole street heard it. Nobody knew from where.', 'b dusk|T:happy|T: Thank you for waiting.', 'b day|N:sad|C: The next morning, there was no door.', 'a day|N:happy|N: And for once, I was early.']],
    ],
  },
  {
    slug: 'iron-orchard', title: 'Iron Orchard', scene: 'orchard', type: 'Manhwa', status: 'Hiatus',
    author: 'Dae Vos', artist: 'Ferrum Lab', genres: ['Action', 'Sci-Fi', 'Drama'], tags: ['Robots', 'Post-apocalyptic', 'Survival'],
    excerpt: 'The last apple trees on earth are guarded by a machine that has forgotten the war is over. Rook has come to steal one apple.',
    synopsis: ['Unit 9 was built to hold a hill for six days. It has held it for sixty years, watering the orchard behind it because nobody ordered it to stop.', 'Rook is a scavenger with a sick brother and a wrench. She has beaten bigger machines, but none of them ever asked her name.'],
    font: 'Impact', accent: '#ff6b4a', tagline: 'It was ordered to hold the hill. It chose to water the trees.',
    cast: { R: { hair: 'hood', hc: '#7a2e1f', top: '#566246', skin: '#d99f76' }, U: { kind: 'robot' } },
    chapters: [
      ['One Apple', ['a dusk||N: Sixty years after the war, the hill was still armed.', 'b dusk|R:flat|R: In, one apple, out. Easy.', 'b dusk|U|U: HALT. THIS HILL IS HELD.', 'b dusk|R:shock|R: It talks. Of course it talks.', 'b dusk|U|U: STATE YOUR NAME.', 'a dusk|R:flat,U|R: ...Rook. Are you going to shoot me?']],
      ['Six Days', ['b dusk|U|U: I WAS ORDERED TO HOLD FOR SIX DAYS.', 'b dusk|R:sad|R: That was sixty years ago.', 'b dusk|U|U: NO ONE SAID STOP.', 'b night|R:flat|R: So you just watered the trees?', 'b night|U|U: THEY WERE THIRSTY.', 'a night|R:sad|N: She had not planned on feeling sorry for it.']],
      ['Rust Season', ['a day|R:flat|R: Your left arm is about to fall off.', 'b day|U|U: IT HAS BEEN ABOUT TO FALL OFF FOR NINE YEARS.', 'b day|R:happy|R: Hold still. I fix things.', 'b day|U|U: YOU CAME TO STEAL THINGS.', 'b dusk|R:happy|R: I can do both.', 'a dusk|R:happy,U|U: THIS IS ACCEPTABLE.']],
      ['Smoke on the Road', ['a dusk||N: Raiders follow scavengers. Everyone knows that.', 'b dusk|R:shock|R: They tracked me. This is my fault.', 'b dusk|U|U: HOW MANY?', 'b dusk|R:sad|R: Too many. You should let them have it.', 'b night|U|U: I HAVE HELD THIS HILL BEFORE.', 'a night|R:flat,U|R: Not with me, you haven’t.']],
      ['Stand Down', ['a night||N: By dawn, the road was quiet.', 'b day|R:sad|R: Nine? Say something.', 'b day|U|U: THE TREES. ARE THEY WELL?', 'b day|R:happy|R: Every one of them.', 'b day|R:sad|R: Unit 9, the war is over. You can stop now.', 'a day|U|U: THEN I WOULD LIKE TO PLANT ANOTHER.']],
    ],
  },
];

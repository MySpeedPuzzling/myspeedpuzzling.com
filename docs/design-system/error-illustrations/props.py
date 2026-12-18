import sys
from gen import run, STYLE
PSTYLE = STYLE.split(" Jigsaw pieces")[0] + " A single isolated object, centered, large, filling about 70% of the frame, nothing else in the picture, no puzzle pieces."
PROPS = {
    "magnifier": "A big magnifying glass tilted 45 degrees, thick round navy rim, coral handle with a navy end cap, the glass lens is plain very light blue with one small white shine highlight.",
    "padlock": "A closed padlock, body coral #EC726F with a white keyhole outline, shackle in light blue-grey metal, friendly rounded shape, with two tiny navy dash marks beside it.",
    "stopwatch": "A cute round stopwatch that just broke in a funny way: its spring pops out of the top like a jack-in-the-box with a boing, one small gear and a screw fly off, the two hands are bent and droopy, white clock face, coral body, light blue button. Funny light mishap mood.",
    "plasters": "Two light sky-blue sticky bandage plasters crossed in an X, each with a small pale square pad in the middle and tiny dots, slightly wrinkled, friendly.",
}
if __name__ == "__main__":
    for n in sys.argv[1].split(","):
        for s in sys.argv[2].split(","):
            run("p_" + n, int(s), PSTYLE + "\n\nSubject: " + PROPS[n])

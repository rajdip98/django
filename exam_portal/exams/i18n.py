"""Words on the exam page itself, in each exam language (falls back to English)."""

UI_STRINGS = {
    "en": {
        "question": "Question", "answered": "answered", "submit": "Submit exam", "clear": "Clear answer",
        "type_answer": "Type your answer", "questions": "Questions", "language": "Language",
        "marks": "marks", "time_left": "Time left",
    },
    "bn": {
        "question": "প্রশ্ন", "answered": "উত্তর দেওয়া হয়েছে", "submit": "পরীক্ষা জমা দাও",
        "clear": "উত্তর মুছে ফেলো", "type_answer": "তোমার উত্তর লেখো", "questions": "প্রশ্নসমূহ",
        "language": "ভাষা", "marks": "নম্বর", "time_left": "বাকি সময়",
    },
    "hi": {
        "question": "प्रश्न", "answered": "उत्तर दिए", "submit": "परीक्षा जमा करें", "clear": "उत्तर मिटाएँ",
        "type_answer": "अपना उत्तर लिखें", "questions": "प्रश्न", "language": "भाषा", "marks": "अंक",
        "time_left": "बचा समय",
    },
}


def ui_strings(language):
    strings = dict(UI_STRINGS["en"])
    strings.update(UI_STRINGS.get(language, {}))
    return strings
